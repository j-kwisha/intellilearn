"""Evaluate the Random Forest on the 80-student synthetic defense dataset.

This is a supplemental synthetic evaluation. It never replaces production
model.pkl or the original 20-record pilot artifacts.
"""

from __future__ import annotations

import json
import math
from pathlib import Path

import matplotlib.pyplot as plt
import pandas as pd
import seaborn as sns
from sklearn.base import clone
from sklearn.ensemble import RandomForestClassifier
from sklearn.metrics import (
    accuracy_score,
    classification_report,
    confusion_matrix,
    f1_score,
    precision_score,
    recall_score,
)
from sklearn.model_selection import StratifiedKFold, cross_val_predict


BASE_DIR = Path(__file__).resolve().parent
DATA_DIR = BASE_DIR / "data"
RESULTS_DIR = BASE_DIR / "results"
FIGURES_DIR = BASE_DIR / "figures"
EXPANDED_DATASET = DATA_DIR / "expanded_80_students.csv"
PILOT_DATASET = DATA_DIR / "original_20_records.csv"

FEATURES = ["quiz_avg", "login_count", "submission_rate", "missed_tasks"]
TARGET = "at_risk"
GROUP = "course_code"
RANDOM_STATE = 42


def wilson_interval(successes: int, total: int, z: float = 1.959963984540054) -> list[float] | None:
    if total <= 0:
        return None
    proportion = successes / total
    denominator = 1 + (z * z / total)
    centre = proportion + (z * z / (2 * total))
    adjustment = z * math.sqrt(
        (proportion * (1 - proportion) / total) + (z * z / (4 * total * total))
    )
    return [
        max(0.0, (centre - adjustment) / denominator),
        min(1.0, (centre + adjustment) / denominator),
    ]


def metric_block(actual: pd.Series, predicted) -> dict:
    matrix = confusion_matrix(actual, predicted, labels=[0, 1])
    tn, fp, fn, tp = (int(value) for value in matrix.ravel())
    specificity = tn / (tn + fp) if (tn + fp) else 0.0
    return {
        "true_negative": tn,
        "false_positive": fp,
        "false_negative": fn,
        "true_positive": tp,
        "accuracy": float(accuracy_score(actual, predicted)),
        "precision": float(precision_score(actual, predicted, zero_division=0)),
        "recall": float(recall_score(actual, predicted, zero_division=0)),
        "f1_score": float(f1_score(actual, predicted, zero_division=0)),
        "specificity": float(specificity),
        "confidence_intervals_95_wilson": {
            "accuracy": wilson_interval(tp + tn, tp + tn + fp + fn),
            "precision": wilson_interval(tp, tp + fp),
            "recall": wilson_interval(tp, tp + fn),
            "specificity": wilson_interval(tn, tn + fp),
        },
    }


def validate_dataset(data: pd.DataFrame) -> None:
    required = ["record_id", GROUP, *FEATURES, "outcome_grade", "outcome_remarks", TARGET]
    missing = [column for column in required if column not in data.columns]
    if missing:
        raise ValueError(f"Expanded dataset is missing: {', '.join(missing)}")
    if len(data) != 80:
        raise ValueError(f"Expected exactly 80 records, received {len(data)}.")
    if data[required].isnull().any().any():
        raise ValueError("Expanded dataset contains blank values in required columns.")
    if set(data[TARGET].astype(int).unique()) != {0, 1}:
        raise ValueError("The expanded target must contain both class 0 and class 1.")
    if data["record_id"].duplicated().any():
        raise ValueError("Expanded record identifiers must be unique.")


def main() -> None:
    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    FIGURES_DIR.mkdir(parents=True, exist_ok=True)

    data = pd.read_csv(EXPANDED_DATASET)
    pilot = pd.read_csv(PILOT_DATASET)
    validate_dataset(data)

    x = data[FEATURES]
    y = data[TARGET].astype(int)
    model = RandomForestClassifier(n_estimators=100, random_state=RANDOM_STATE)

    folds = StratifiedKFold(n_splits=5, shuffle=True, random_state=RANDOM_STATE)
    cv_predictions = cross_val_predict(model, x, y, cv=folds, method="predict")
    cv_metrics = metric_block(y, cv_predictions)

    fold_rows = []
    for fold_number, (train_indexes, test_indexes) in enumerate(folds.split(x, y), start=1):
        fold_model = clone(model).fit(x.iloc[train_indexes], y.iloc[train_indexes])
        fold_predictions = fold_model.predict(x.iloc[test_indexes])
        metrics = metric_block(y.iloc[test_indexes], fold_predictions)
        fold_rows.append(
            {
                "fold": fold_number,
                "training_records": int(len(train_indexes)),
                "testing_records": int(len(test_indexes)),
                **{key: metrics[key] for key in ["accuracy", "precision", "recall", "f1_score", "specificity"]},
            }
        )
    pd.DataFrame(fold_rows).to_csv(RESULTS_DIR / "rf_expanded_fold_results.csv", index=False)

    course_predictions = pd.Series(index=data.index, dtype="int64")
    course_rows = []
    for held_out_course in sorted(data[GROUP].unique()):
        training = data[GROUP] != held_out_course
        testing = ~training
        held_out_model = clone(model).fit(x.loc[training], y.loc[training])
        predicted = held_out_model.predict(x.loc[testing])
        course_predictions.loc[testing] = predicted
        metrics = metric_block(y.loc[testing], predicted)
        course_rows.append(
            {
                "held_out_course": held_out_course,
                "training_records": int(training.sum()),
                "testing_records": int(testing.sum()),
                **{key: metrics[key] for key in ["accuracy", "precision", "recall", "f1_score", "specificity"]},
            }
        )
    course_predictions = course_predictions.astype(int)
    course_metrics = metric_block(y, course_predictions)
    pd.DataFrame(course_rows).to_csv(
        RESULTS_DIR / "rf_expanded_course_holdout_results.csv", index=False
    )

    pilot_model = clone(model).fit(pilot[FEATURES], pilot[TARGET].astype(int))
    pilot_predictions = pilot_model.predict(x)
    pilot_validation_metrics = metric_block(y, pilot_predictions)

    final_model = clone(model).fit(x, y)
    importances = pd.DataFrame(
        {"feature": FEATURES, "importance": final_model.feature_importances_}
    ).sort_values("importance", ascending=False)
    importances.to_csv(RESULTS_DIR / "rf_expanded_feature_importance.csv", index=False)

    class_counts = y.value_counts().sort_index()
    unique_counts = {feature: int(data[feature].nunique()) for feature in FEATURES}
    constant_features = [feature for feature, count in unique_counts.items() if count == 1]
    course_distribution = (
        data.groupby([GROUP, TARGET]).size().unstack(fill_value=0).rename(columns={0: "not_at_risk", 1: "at_risk"})
    )

    diagnostics = {
        "record_count": int(len(data)),
        "course_count": int(data[GROUP].nunique()),
        "class_distribution": {
            "not_at_risk": int(class_counts.get(0, 0)),
            "at_risk": int(class_counts.get(1, 0)),
        },
        "course_distribution": course_distribution.reset_index().to_dict(orient="records"),
        "feature_unique_value_counts": unique_counts,
        "constant_features": constant_features,
        "quiz_average_range": [float(data["quiz_avg"].min()), float(data["quiz_avg"].max())],
        "outcome_grade_range": [float(data["outcome_grade"].min()), float(data["outcome_grade"].max())],
        "label_definition": "at_risk = 1 when final course remarks are Failed (overall grade below 75)",
        "limitations": [
            "All 80 records are synthetic title-defense demonstration data, not observations from real learners.",
            "The pass/fail groups were deliberately generated with separated score ranges.",
            "Quiz average contributes to the final course grade used to define the target label.",
            "All students completed every published assessment, making login_count, submission_rate, and missed_tasks constant in this snapshot.",
            "The results demonstrate pipeline behavior and reproducibility; they do not establish real-world predictive validity.",
        ],
    }
    with (RESULTS_DIR / "rf_expanded_dataset_diagnostics.json").open("w", encoding="utf-8") as file:
        json.dump(diagnostics, file, indent=2)

    metrics = {
        "dataset": EXPANDED_DATASET.name,
        "dataset_kind": "synthetic title-defense demonstration data",
        "record_count": int(len(data)),
        "not_at_risk_count": int(class_counts.get(0, 0)),
        "at_risk_count": int(class_counts.get(1, 0)),
        "features": FEATURES,
        "target": TARGET,
        "random_state": RANDOM_STATE,
        "trees": 100,
        "expanded_5_fold_stratified_cross_validation": cv_metrics,
        "leave_one_course_out_validation": course_metrics,
        "original_20_record_model_on_expanded_dataset": pilot_validation_metrics,
        "interpretation": "Supplemental synthetic evaluation only; retain the original pilot and report the dataset limitations.",
    }
    with (RESULTS_DIR / "rf_expanded_metrics.json").open("w", encoding="utf-8") as file:
        json.dump(metrics, file, indent=2)

    report = classification_report(
        y,
        cv_predictions,
        labels=[0, 1],
        target_names=["Not at risk", "At risk"],
        output_dict=True,
        zero_division=0,
    )
    pd.DataFrame(report).transpose().to_csv(
        RESULTS_DIR / "rf_expanded_classification_report.csv", index_label="class"
    )

    prediction_rows = data.copy()
    prediction_rows["predicted_expanded_cv"] = cv_predictions
    prediction_rows["predicted_course_holdout"] = course_predictions
    prediction_rows["predicted_original_pilot_model"] = pilot_predictions
    prediction_rows["expanded_cv_correct"] = y.to_numpy() == cv_predictions
    prediction_rows.to_csv(RESULTS_DIR / "rf_expanded_predictions.csv", index=False)

    comparison_rows = []
    for name, result in [
        ("Expanded 80-record 5-fold CV", cv_metrics),
        ("Expanded 80-record leave-one-course-out", course_metrics),
        ("Original 20-record model tested on expanded 80", pilot_validation_metrics),
    ]:
        comparison_rows.append(
            {"evaluation": name, **{key: result[key] for key in ["accuracy", "precision", "recall", "f1_score", "specificity"]}}
        )
    pd.DataFrame(comparison_rows).to_csv(
        RESULTS_DIR / "rf_expanded_evaluation_comparison.csv", index=False
    )

    sns.set_theme(style="whitegrid")
    cv_matrix = confusion_matrix(y, cv_predictions, labels=[0, 1])
    plt.figure(figsize=(6.4, 5.2))
    sns.heatmap(
        cv_matrix,
        annot=True,
        fmt="d",
        cmap="Blues",
        cbar=False,
        xticklabels=["Not at risk", "At risk"],
        yticklabels=["Not at risk", "At risk"],
    )
    plt.title("Expanded Synthetic Dataset Confusion Matrix\n5-Fold Stratified Cross-Validation")
    plt.xlabel("Predicted classification")
    plt.ylabel("Outcome label")
    plt.tight_layout()
    plt.savefig(FIGURES_DIR / "rf_expanded_confusion_matrix.png", dpi=300)
    plt.close()

    plt.figure(figsize=(7.2, 4.6))
    sns.barplot(data=importances, x="importance", y="feature", color="#2f6fb2")
    plt.title("Random Forest Feature Importance\n80-Record Synthetic Dataset")
    plt.xlabel("Importance")
    plt.ylabel("Feature")
    plt.tight_layout()
    plt.savefig(FIGURES_DIR / "rf_expanded_feature_importance.png", dpi=300)
    plt.close()

    labelled = data.assign(outcome=data[TARGET].map({0: "Not at risk", 1: "At risk"}))
    plt.figure(figsize=(7.4, 4.8))
    sns.boxplot(data=labelled, x="outcome", y="quiz_avg", hue="outcome", palette="Set2", legend=False)
    sns.stripplot(data=labelled, x="outcome", y="quiz_avg", color="#243447", alpha=0.55, size=4)
    plt.title("Quiz Average Distribution by Synthetic Outcome Label")
    plt.xlabel("Outcome label")
    plt.ylabel("Quiz average (%)")
    plt.tight_layout()
    plt.savefig(FIGURES_DIR / "rf_expanded_quiz_distribution.png", dpi=300)
    plt.close()

    print("Expanded Random Forest evaluation completed.")
    print(f"Records: {len(data)} ({class_counts.get(0, 0)} not at risk, {class_counts.get(1, 0)} at risk)")
    print(f"Constant features: {', '.join(constant_features) if constant_features else 'none'}")
    print(
        "5-fold CV: "
        f"accuracy={cv_metrics['accuracy']:.4f}, precision={cv_metrics['precision']:.4f}, "
        f"recall={cv_metrics['recall']:.4f}, F1={cv_metrics['f1_score']:.4f}"
    )
    print("Interpret as a synthetic pipeline check, not real-world predictive validation.")


if __name__ == "__main__":
    main()
