"""Evaluate live AI essay grading on a fixed controlled pilot set."""

from __future__ import annotations

import json
import math
import os
import sys
import time
from pathlib import Path

import matplotlib.pyplot as plt
import pandas as pd
import seaborn as sns
from dotenv import load_dotenv
from sklearn.metrics import accuracy_score, confusion_matrix, f1_score, precision_score, recall_score


BASE_DIR = Path(__file__).resolve().parent
AI_DIR = BASE_DIR.parent
DATA_FILE = BASE_DIR / "data" / "essay_grading_test_cases.json"
RESULTS_DIR = BASE_DIR / "results"
FIGURES_DIR = BASE_DIR / "figures"


def main() -> None:
    load_dotenv(AI_DIR / ".env", override=False)
    if not os.getenv("GROQ_API_KEY"):
        raise SystemExit("GROQ_API_KEY is missing from ai-service/.env")

    os.chdir(AI_DIR)
    sys.path.insert(0, str(AI_DIR))
    import app as app_module
    app_module.groq_client = app_module.groq_client.with_options(max_retries=0)
    grade_essay = app_module.grade_essay

    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    FIGURES_DIR.mkdir(parents=True, exist_ok=True)
    dataset = json.loads(DATA_FILE.read_text(encoding="utf-8"))
    passing_percentage = float(dataset["passing_percentage"])
    rows = []

    cases = dataset["cases"]
    case_limit = int(os.getenv("ESSAY_CASE_LIMIT", "0"))
    if case_limit > 0:
        cases = cases[:case_limit]
    max_attempts = int(os.getenv("ESSAY_MAX_ATTEMPTS", "5"))

    for index, case in enumerate(cases, start=1):
        print(f"Starting {index}/{len(cases)}: {case['essay_id']}", flush=True)
        payload = {
            "question": dataset["question"],
            "reference_material": dataset["reference_material"],
            "max_points": dataset["max_points"],
            "rubric": dataset["rubric"],
            "answer": case["answer"],
        }
        started = time.perf_counter()
        result = None
        error = ""
        for attempt in range(1, max_attempts + 1):
            try:
                result = grade_essay(payload)
                break
            except Exception as exc:
                error = str(getattr(exc, "detail", exc))
                if attempt < max_attempts:
                    headers = getattr(exc, "headers", None) or {}
                    try:
                        wait_seconds = max(1, int(math.ceil(float(headers.get("Retry-After", 5 * attempt)))))
                    except (TypeError, ValueError):
                        wait_seconds = 5 * attempt
                    print(
                        f"Retrying {case['essay_id']} in {wait_seconds} seconds "
                        f"({attempt}/{max_attempts})...",
                        flush=True,
                    )
                    time.sleep(wait_seconds + 1)
        elapsed = time.perf_counter() - started

        expected_score = float(case["provisional_reference_score"])
        expected_percentage = expected_score / float(dataset["max_points"]) * 100
        expected_pass = expected_percentage >= passing_percentage
        if result is None:
            ai_score = math.nan
            ai_percentage = math.nan
            ai_pass = False
            absolute_error = math.nan
            criteria = ""
            overall_feedback = ""
        else:
            ai_score = float(result["total_score"])
            ai_percentage = float(result["percentage"])
            ai_pass = ai_percentage >= passing_percentage
            absolute_error = abs(ai_score - expected_score)
            criteria = json.dumps(result.get("criteria", []), ensure_ascii=False)
            overall_feedback = result.get("overall_feedback", "")

        rows.append({
            "essay_id": case["essay_id"],
            "answer": case["answer"],
            "provisional_reference_score": expected_score,
            "provisional_reference_pass": expected_pass,
            "ai_score": ai_score,
            "ai_percentage": ai_percentage,
            "ai_pass": ai_pass,
            "absolute_score_error": absolute_error,
            "latency_seconds": round(elapsed, 3),
            "ai_criteria_results": criteria,
            "ai_overall_feedback": overall_feedback,
            "error": error if result is None else "",
            "instructor_1_score": "",
            "instructor_2_score": "",
            "agreed_human_score": "",
            "human_notes": "",
        })
        pd.DataFrame(rows).to_csv(RESULTS_DIR / "essay_grading_checkpoint.csv", index=False)
        print(f"Completed {index}/{len(cases)}: {case['essay_id']}", flush=True)
        time.sleep(0.5)

    results = pd.DataFrame(rows)
    results.to_csv(RESULTS_DIR / "essay_grading_live_results.csv", index=False)
    checkpoint = RESULTS_DIR / "essay_grading_checkpoint.csv"
    if checkpoint.exists():
        checkpoint.unlink()
    valid = results[results["error"] == ""].copy()
    if valid.empty:
        raise SystemExit("No essay case produced a valid grade.")

    expected = valid["provisional_reference_pass"].astype(int)
    actual = valid["ai_pass"].astype(int)
    matrix = confusion_matrix(expected, actual, labels=[0, 1])
    tn, fp, fn, tp = matrix.ravel()
    errors = valid["absolute_score_error"].astype(float)
    squared_errors = (valid["ai_score"].astype(float) - valid["provisional_reference_score"].astype(float)) ** 2
    metrics = {
        "test_count": int(len(results)),
        "valid_grade_count": int(len(valid)),
        "failed_request_count": int(len(results) - len(valid)),
        "passing_percentage": passing_percentage,
        "reference_type": "provisional controlled-case scores pending two-instructor validation",
        "true_negative": int(tn),
        "false_positive": int(fp),
        "false_negative": int(fn),
        "true_positive": int(tp),
        "pass_fail_accuracy": float(accuracy_score(expected, actual)),
        "pass_fail_precision": float(precision_score(expected, actual, zero_division=0)),
        "pass_fail_recall": float(recall_score(expected, actual, zero_division=0)),
        "pass_fail_f1_score": float(f1_score(expected, actual, zero_division=0)),
        "mean_absolute_error_points": float(errors.mean()),
        "root_mean_squared_error_points": float(math.sqrt(squared_errors.mean())),
        "within_one_point_count": int((errors <= 1).sum()),
        "within_two_points_count": int((errors <= 2).sum()),
        "mean_latency_seconds": float(valid["latency_seconds"].mean()),
        "note": "Replace provisional scores with two instructors' agreed scores before reporting final research accuracy.",
    }
    with (RESULTS_DIR / "essay_grading_automated_metrics.json").open("w", encoding="utf-8") as file:
        json.dump(metrics, file, indent=2)

    sns.set_theme(style="whitegrid")
    plt.figure(figsize=(6.4, 5.2))
    sns.heatmap(
        matrix,
        annot=True,
        fmt="d",
        cmap="Greens",
        cbar=False,
        xticklabels=["Fail", "Pass"],
        yticklabels=["Fail", "Pass"],
    )
    plt.title("AI Essay Grading Pass/Fail Confusion Matrix\nControlled Pilot Cases")
    plt.xlabel("AI classification")
    plt.ylabel("Provisional reference classification")
    plt.tight_layout()
    plt.savefig(FIGURES_DIR / "essay_grading_confusion_matrix.png", dpi=300)
    plt.close()

    plt.figure(figsize=(6.4, 5.2))
    plt.scatter(valid["provisional_reference_score"], valid["ai_score"], color="#2f6f5e", s=55)
    plt.plot([0, dataset["max_points"]], [0, dataset["max_points"]], "--", color="#555555", label="Exact agreement")
    plt.xlim(-0.3, dataset["max_points"] + 0.3)
    plt.ylim(-0.3, dataset["max_points"] + 0.3)
    plt.title("AI Score Compared with Provisional Reference Score")
    plt.xlabel("Provisional reference score")
    plt.ylabel("AI score")
    plt.legend()
    plt.tight_layout()
    plt.savefig(FIGURES_DIR / "essay_grading_score_comparison.png", dpi=300)
    plt.close()

    print("Essay grading live pilot completed.")
    print(f"Valid grades: {len(valid)}/{len(results)}")
    print(f"Pass/fail accuracy: {metrics['pass_fail_accuracy']:.4f}")
    print(f"Precision: {metrics['pass_fail_precision']:.4f}")
    print(f"Recall: {metrics['pass_fail_recall']:.4f}")
    print(f"F1-score: {metrics['pass_fail_f1_score']:.4f}")
    print(f"Mean absolute error: {metrics['mean_absolute_error_points']:.4f} points")
    print("Two-instructor validation is still required for final research reporting.")


if __name__ == "__main__":
    main()
