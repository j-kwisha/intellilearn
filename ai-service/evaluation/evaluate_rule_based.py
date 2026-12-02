"""Exercise IntelliLearn's actual rule-based AI functions at their boundaries."""

from __future__ import annotations

import json
import os
import sys
import warnings
from pathlib import Path

import matplotlib.pyplot as plt
import pandas as pd


BASE_DIR = Path(__file__).resolve().parent
AI_DIR = BASE_DIR.parent
RESULTS_DIR = BASE_DIR / "results"
FIGURES_DIR = BASE_DIR / "figures"

# Importing app.py constructs the Groq client, but these tests never call Groq.
os.environ.setdefault("GROQ_API_KEY", "gsk_evaluation_only_not_used")
os.chdir(AI_DIR)
sys.path.insert(0, str(AI_DIR))
warnings.filterwarnings("ignore", message="X does not have valid feature names")

from app import RecommendRequest, StudentData, predict, recommend  # noqa: E402


def normalize(value):
    if isinstance(value, float):
        return round(value, 4)
    return value


def main() -> None:
    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    FIGURES_DIR.mkdir(parents=True, exist_ok=True)
    rows = []

    reason_cases = [
        ("R01", "Quiz immediately below 70", dict(quiz_avg=69.99, login_count=10, submission_rate=1, missed_tasks=0), ["Low quiz performance"]),
        ("R02", "Quiz exactly 70", dict(quiz_avg=70, login_count=10, submission_rate=1, missed_tasks=0), []),
        ("R03", "Two missed tasks", dict(quiz_avg=80, login_count=10, submission_rate=1, missed_tasks=2), []),
        ("R04", "Three missed tasks", dict(quiz_avg=80, login_count=10, submission_rate=1, missed_tasks=3), ["Missed multiple tasks"]),
        ("R05", "Submission rate immediately below 0.80", dict(quiz_avg=80, login_count=10, submission_rate=0.79, missed_tasks=0), ["Low submission rate"]),
        ("R06", "Submission rate exactly 0.80", dict(quiz_avg=80, login_count=10, submission_rate=0.80, missed_tasks=0), []),
        ("R07", "Four active submission days", dict(quiz_avg=80, login_count=4, submission_rate=1, missed_tasks=0), ["Low platform activity"]),
        ("R08", "Five active submission days", dict(quiz_avg=80, login_count=5, submission_rate=1, missed_tasks=0), []),
        ("R09", "All explanation conditions triggered", dict(quiz_avg=40, login_count=2, submission_rate=0.40, missed_tasks=5), ["Low quiz performance", "Missed multiple tasks", "Low submission rate", "Low platform activity"]),
        ("R10", "No explanation conditions triggered", dict(quiz_avg=85, login_count=10, submission_rate=0.95, missed_tasks=0), []),
    ]

    for test_id, description, inputs, expected in reason_cases:
        actual = predict(StudentData(**inputs))["reasons"]
        passed = actual == expected
        rows.append({
            "test_id": test_id,
            "component": "risk explanation rules",
            "description": description,
            "input": json.dumps({key: normalize(value) for key, value in inputs.items()}),
            "expected": json.dumps(expected),
            "actual": json.dumps(actual),
            "passed": passed,
        })

    recommendation_cases = [
        ("R11", "Quiz immediately below 70", 69.99, "programming", True, 2),
        ("R12", "Quiz exactly 70", 70, "programming", False, 0),
        ("R13", "Quiz above 70", 90, "networking", False, 0),
        ("R14", "Known programming topic", 55, "programming", True, 2),
        ("R15", "Topic normalization", 55, "Data Privacy", True, 2),
        ("R16", "Unknown topic uses defaults", 55, "unknown topic", True, 3),
    ]

    for test_id, description, quiz_avg, topic, expected_need, expected_count in recommendation_cases:
        actual = recommend(RecommendRequest(quiz_avg=quiz_avg, topic=topic))
        actual_need = actual["needs_recommendation"]
        actual_count = len(actual["recommendations"])
        passed = actual_need == expected_need and actual_count == expected_count
        rows.append({
            "test_id": test_id,
            "component": "recommendation rules",
            "description": description,
            "input": json.dumps({"quiz_avg": quiz_avg, "topic": topic}),
            "expected": json.dumps({"needs_recommendation": expected_need, "resource_count": expected_count}),
            "actual": json.dumps({"needs_recommendation": actual_need, "resource_count": actual_count}),
            "passed": passed,
        })

    results = pd.DataFrame(rows)
    results.to_csv(RESULTS_DIR / "rule_based_test_results.csv", index=False)

    passed_count = int(results["passed"].sum())
    total_count = int(len(results))
    failed_count = total_count - passed_count
    summary = {
        "test_count": total_count,
        "passed": passed_count,
        "failed": failed_count,
        "conformance_rate": passed_count / total_count if total_count else 0,
        "scope": "Risk-explanation and learning-resource recommendation boundary rules",
    }
    with (RESULTS_DIR / "rule_based_metrics.json").open("w", encoding="utf-8") as file:
        json.dump(summary, file, indent=2)

    colors = ["#2f6f5e", "#b75555"]
    plt.figure(figsize=(7, 4.5))
    bars = plt.bar(["Passed", "Failed"], [passed_count, failed_count], color=colors, width=0.55)
    plt.title("Rule-Based Component Conformance Test")
    plt.ylabel("Number of test cases")
    plt.ylim(0, max(total_count, 1) + 2)
    for bar, value in zip(bars, [passed_count, failed_count]):
        plt.text(bar.get_x() + bar.get_width() / 2, value + 0.25, str(value), ha="center", fontweight="bold")
    plt.figtext(0.5, 0.01, f"{passed_count}/{total_count} boundary cases passed ({summary['conformance_rate']:.0%})", ha="center")
    plt.tight_layout(rect=(0, 0.05, 1, 1))
    plt.savefig(FIGURES_DIR / "rule_based_conformance.png", dpi=300)
    plt.close()

    print("Rule-based component evaluation completed.")
    print(f"Passed: {passed_count}/{total_count}")
    print(f"Conformance rate: {summary['conformance_rate']:.4f}")
    print(f"Results: {RESULTS_DIR / 'rule_based_test_results.csv'}")
    print(f"Figure: {FIGURES_DIR / 'rule_based_conformance.png'}")
    if failed_count:
        print("Failed cases:")
        for test_id in results.loc[~results["passed"], "test_id"]:
            print(f"- {test_id}")
        raise SystemExit(1)


if __name__ == "__main__":
    main()
