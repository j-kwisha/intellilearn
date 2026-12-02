"""Evaluate the 20-record Random Forest pilot without replacing production model.pkl."""

from __future__ import annotations

import json
from pathlib import Path

import joblib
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
DATASET = DATA_DIR / "original_20_records.csv"

FEATURES = ["quiz_avg", "login_count", "submission_rate", "missed_tasks"]
TARGET = "at_risk"
RANDOM_STATE = 42


def main() -> None:
    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    FIGURES_DIR.mkdir(parents=True, exist_ok=True)

    if not DATASET.exists():
        raise FileNotFoundError(
            f"Missing {DATASET}. Copy ai-service/data.csv there before running this script."
        )

    data = pd.read_csv(DATASET)
    required = FEATURES + [TARGET]
    missing = [column for column in required if column not in data.columns]
    if missing:
        raise ValueError(f"Dataset is missing required columns: {', '.join(missing)}")
    if data[required].isnull().any().any():
        raise ValueError("Dataset contains blank values in required columns.")

    class_counts = data[TARGET].value_counts().sort_index()
    if not {0, 1}.issubset(set(class_counts.index)):
        raise ValueError("The target must contain both class 0 and class 1.")
    if class_counts.min() < 5:
        raise ValueError("Five-fold evaluation requires at least five records in each class.")

    x = data[FEATURES]
    y = data[TARGET].astype(int)
    model = RandomForestClassifier(n_estimators=100, random_state=RANDOM_STATE)
    folds = StratifiedKFold(n_splits=5, shuffle=True, random_state=RANDOM_STATE)

    predictions = cross_val_predict(model, x, y, cv=folds, method="predict")
    matrix = confusion_matrix(y, predictions, labels=[0, 1])
    tn, fp, fn, tp = matrix.ravel()
    specificity = tn / (tn + fp) if (tn + fp) else 0.0

    metrics = {
        "dataset": DATASET.name,
        "record_count": int(len(data)),
        "not_at_risk_count": int(class_counts.get(0, 0)),
        "at_risk_count": int(class_counts.get(1, 0)),
        "evaluation_method": "5-fold stratified cross-validation",
        "random_state": RANDOM_STATE,
        "trees": 100,
        "true_negative": int(tn),
        "false_positive": int(fp),
        "false_negative": int(fn),
        "true_positive": int(tp),
        "accuracy": float(accuracy_score(y, predictions)),
        "precision": float(precision_score(y, predictions, zero_division=0)),
        "recall": float(recall_score(y, predictions, zero_division=0)),
        "f1_score": float(f1_score(y, predictions, zero_division=0)),
        "specificity": float(specificity),
    }

    with (RESULTS_DIR / "rf_metrics.json").open("w", encoding="utf-8") as file:
        json.dump(metrics, file, indent=2)

    report = classification_report(
        y,
        predictions,
        labels=[0, 1],
        target_names=["Not at risk", "At risk"],
        output_dict=True,
        zero_division=0,
    )
    pd.DataFrame(report).transpose().to_csv(
        RESULTS_DIR / "rf_classification_report.csv", index_label="class"
    )

    prediction_rows = data.copy()
    prediction_rows.insert(0, "record_id", range(1, len(data) + 1))
    prediction_rows["predicted_at_risk"] = predictions
    prediction_rows["correct"] = y.to_numpy() == predictions
    prediction_rows.to_csv(RESULTS_DIR / "rf_predictions.csv", index=False)

    fold_rows = []
    for fold_number, (train_indexes, test_indexes) in enumerate(folds.split(x, y), start=1):
        fold_model = clone(model)
        fold_model.fit(x.iloc[train_indexes], y.iloc[train_indexes])
        fold_predictions = fold_model.predict(x.iloc[test_indexes])
        fold_actual = y.iloc[test_indexes]
        fold_rows.append(
            {
                "fold": fold_number,
                "training_records": int(len(train_indexes)),
                "testing_records": int(len(test_indexes)),
                "accuracy": accuracy_score(fold_actual, fold_predictions),
                "precision": precision_score(fold_actual, fold_predictions, zero_division=0),
                "recall": recall_score(fold_actual, fold_predictions, zero_division=0),
                "f1_score": f1_score(fold_actual, fold_predictions, zero_division=0),
            }
        )
    pd.DataFrame(fold_rows).to_csv(RESULTS_DIR / "rf_fold_results.csv", index=False)

    final_pilot_model = clone(model)
    final_pilot_model.fit(x, y)
    joblib.dump(final_pilot_model, RESULTS_DIR / "pilot_model.pkl")

    importances = pd.DataFrame(
        {"feature": FEATURES, "importance": final_pilot_model.feature_importances_}
    ).sort_values("importance", ascending=False)
    importances.to_csv(RESULTS_DIR / "rf_feature_importance.csv", index=False)

    sns.set_theme(style="whitegrid")
    plt.figure(figsize=(6.4, 5.2))
    sns.heatmap(
        matrix,
        annot=True,
        fmt="d",
        cmap="Blues",
        cbar=False,
        xticklabels=["Not at risk", "At risk"],
        yticklabels=["Not at risk", "At risk"],
    )
    plt.title("Random Forest Confusion Matrix\n5-Fold Stratified Cross-Validation")
    plt.xlabel("Predicted classification")
    plt.ylabel("Actual classification")
    plt.tight_layout()
    plt.savefig(FIGURES_DIR / "rf_confusion_matrix.png", dpi=300)
    plt.close()

    plt.figure(figsize=(7.2, 4.6))
    sns.barplot(data=importances, x="importance", y="feature", color="#2f6fb2")
    plt.title("Random Forest Feature Importance\n20-Record Pilot Dataset")
    plt.xlabel("Importance")
    plt.ylabel("Feature")
    plt.tight_layout()
    plt.savefig(FIGURES_DIR / "rf_feature_importance.png", dpi=300)
    plt.close()

    print("Random Forest pilot evaluation completed.")
    print(f"Records: {metrics['record_count']}")
    print(f"Accuracy: {metrics['accuracy']:.4f}")
    print(f"Precision: {metrics['precision']:.4f}")
    print(f"Recall: {metrics['recall']:.4f}")
    print(f"F1-score: {metrics['f1_score']:.4f}")
    print(f"Specificity: {metrics['specificity']:.4f}")
    print(f"Results: {RESULTS_DIR}")
    print(f"Figures: {FIGURES_DIR}")


if __name__ == "__main__":
    main()
