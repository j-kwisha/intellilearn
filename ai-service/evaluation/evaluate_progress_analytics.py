"""Reproducible checks for the revised descriptive learning analytics.

This evaluates calculation correctness and recommendation-trigger behavior. It does
not claim predictive validity and does not use the earlier synthetic risk labels.
"""
from __future__ import annotations

import json
from pathlib import Path


CASES = [
    {"name": "new student", "modules": ["pending", "pending", "pending"], "scores": [], "expected_completion": 0, "expected_average": None},
    {"name": "partial progress", "modules": ["done", "in_progress", "pending"], "scores": [70, 80], "expected_completion": 33.33, "expected_average": 75},
    {"name": "complete course", "modules": ["done", "done", "done"], "scores": [85, 90, 95], "expected_completion": 100, "expected_average": 90},
    {"name": "completion without assessment", "modules": ["done", "pending"], "scores": [], "expected_completion": 50, "expected_average": None},
]

RECOMMENDATION_CASES = [
    {"scores": [85, 90], "pending": 0, "needs_action": False},
    {"scores": [68, 82], "pending": 0, "needs_action": True},
    {"scores": [], "pending": 2, "needs_action": True},
    {"scores": [78], "pending": 1, "needs_action": True},
    {"scores": [75, 80], "pending": 0, "needs_action": False},
    {"scores": [40], "pending": 0, "needs_action": True},
]


def completion_percent(statuses):
    return round(sum(status == "done" for status in statuses) / len(statuses) * 100, 2) if statuses else 0


def assessment_average(scores):
    return round(sum(scores) / len(scores), 2) if scores else None


def needs_recommendation(scores, pending):
    return any(score < 75 for score in scores) or pending > 0


def binary_metrics(labels, predictions):
    tp = sum(label and prediction for label, prediction in zip(labels, predictions))
    fp = sum(not label and prediction for label, prediction in zip(labels, predictions))
    fn = sum(label and not prediction for label, prediction in zip(labels, predictions))
    precision = tp / (tp + fp) if tp + fp else 0
    recall = tp / (tp + fn) if tp + fn else 0
    f1 = 2 * precision * recall / (precision + recall) if precision + recall else 0
    return {"precision": round(precision, 4), "recall": round(recall, 4), "f1": round(f1, 4), "tp": tp, "fp": fp, "fn": fn}


def main():
    calculation_rows = []
    for case in CASES:
        actual_completion = completion_percent(case["modules"])
        actual_average = assessment_average(case["scores"])
        calculation_rows.append({
            "case": case["name"], "completion_expected": case["expected_completion"], "completion_actual": actual_completion,
            "assessment_expected": case["expected_average"], "assessment_actual": actual_average,
            "passed": abs(actual_completion - case["expected_completion"]) < 0.01 and actual_average == case["expected_average"],
        })
    labels = [case["needs_action"] for case in RECOMMENDATION_CASES]
    predictions = [needs_recommendation(case["scores"], case["pending"]) for case in RECOMMENDATION_CASES]
    result = {
        "method": "descriptive learning analytics and transparent recommendation triggers",
        "predictive_claim": False,
        "calculation_cases": len(calculation_rows),
        "calculation_exact_agreement": round(sum(row["passed"] for row in calculation_rows) / len(calculation_rows), 4),
        "calculation_results": calculation_rows,
        "recommendation_trigger_metrics": binary_metrics(labels, predictions),
        "note": "These controlled cases verify implementation correctness; they are not evidence of student-outcome prediction accuracy.",
    }
    output = Path(__file__).parent / "results" / "progress_analytics_evaluation.json"
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(json.dumps(result, indent=2), encoding="utf-8")
    print(json.dumps(result, indent=2))


if __name__ == "__main__":
    main()
