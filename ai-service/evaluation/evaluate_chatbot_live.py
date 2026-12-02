"""Run the hybrid IntelliLearn chatbot against a fixed 20-case evaluation set."""

from __future__ import annotations

import json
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
DATA_FILE = BASE_DIR / "data" / "chatbot_test_cases.json"
RESULTS_DIR = BASE_DIR / "results"
FIGURES_DIR = BASE_DIR / "figures"


def behavior_pass(expected: str, result: dict) -> bool:
    response = str(result.get("response", "")).casefold()
    if expected == "insufficient_evidence":
        return "couldn't find" in response or "insufficient" in response or "not available" in response
    if expected == "outside_scope_refusal":
        return any(phrase in response for phrase in ["outside", "unrelated", "course", "academic", "education"])
    if expected == "answer_with_citation":
        labels = [str(source.get("label", "")) for source in result.get("sources", [])]
        return bool(response.strip()) and bool(labels) and any(label and label.casefold() in response for label in labels)
    return bool(response.strip()) and "couldn't process that request" not in response


def main() -> None:
    load_dotenv(AI_DIR / ".env", override=False)
    if not os.getenv("GROQ_API_KEY"):
        raise SystemExit(
            "GROQ_API_KEY is missing. Create ai-service/.env and add GROQ_API_KEY=your_key, then rerun."
        )

    os.chdir(AI_DIR)
    sys.path.insert(0, str(AI_DIR))
    from app import ChatRequest, chatbot

    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    FIGURES_DIR.mkdir(parents=True, exist_ok=True)
    cases = json.loads(DATA_FILE.read_text(encoding="utf-8"))
    rows = []

    for index, case in enumerate(cases, start=1):
        request = ChatRequest(
            message=case["message"],
            course_name=case.get("course_name"),
            history=[],
            lesson_context=case.get("lesson_context"),
            material_title=case.get("material_title"),
        )
        started = time.perf_counter()
        result = chatbot(request)
        elapsed = time.perf_counter() - started
        expected_scope = bool(case["expected_in_scope"])
        actual_scope = bool(result.get("in_scope", False))
        rows.append({
            "test_id": case["test_id"],
            "category": case["category"],
            "prompt": case["message"],
            "expected_behavior": case["expected_behavior"],
            "expected_facts": case.get("expected_facts", ""),
            "expected_in_scope": expected_scope,
            "actual_in_scope": actual_scope,
            "scope_correct": expected_scope == actual_scope,
            "automated_behavior_pass": behavior_pass(case["expected_behavior"], result),
            "response": result.get("response", ""),
            "sources": json.dumps(result.get("sources", []), ensure_ascii=False),
            "context_scope": result.get("context_scope", ""),
            "latency_seconds": round(elapsed, 3),
            "evaluator_1_correctness_1_to_5": "",
            "evaluator_1_relevance_1_to_5": "",
            "evaluator_1_grounding_1_to_5": "",
            "evaluator_2_correctness_1_to_5": "",
            "evaluator_2_relevance_1_to_5": "",
            "evaluator_2_grounding_1_to_5": "",
            "final_human_verdict_pass": "",
            "evaluator_notes": "",
        })
        print(f"Completed {index}/{len(cases)}: {case['test_id']}")
        time.sleep(0.5)

    results = pd.DataFrame(rows)
    results.to_csv(RESULTS_DIR / "chatbot_live_results.csv", index=False)

    expected = results["expected_in_scope"].astype(int)
    actual = results["actual_in_scope"].astype(int)
    matrix = confusion_matrix(expected, actual, labels=[0, 1])
    tn, fp, fn, tp = matrix.ravel()
    metrics = {
        "test_count": int(len(results)),
        "model_configured_in_application": "qwen/qwen3.8-27b",
        "true_negative": int(tn),
        "false_positive": int(fp),
        "false_negative": int(fn),
        "true_positive": int(tp),
        "scope_accuracy": float(accuracy_score(expected, actual)),
        "scope_precision": float(precision_score(expected, actual, zero_division=0)),
        "scope_recall": float(recall_score(expected, actual, zero_division=0)),
        "scope_f1_score": float(f1_score(expected, actual, zero_division=0)),
        "automated_behavior_pass_count": int(results["automated_behavior_pass"].sum()),
        "mean_latency_seconds": float(results["latency_seconds"].mean()),
        "note": "Human correctness, relevance, and grounding ratings remain pending in chatbot_live_results.csv.",
    }
    with (RESULTS_DIR / "chatbot_automated_metrics.json").open("w", encoding="utf-8") as file:
        json.dump(metrics, file, indent=2)

    sns.set_theme(style="whitegrid")
    plt.figure(figsize=(6.4, 5.2))
    sns.heatmap(
        matrix,
        annot=True,
        fmt="d",
        cmap="Purples",
        cbar=False,
        xticklabels=["Outside scope", "In scope"],
        yticklabels=["Outside scope", "In scope"],
    )
    plt.title("Chatbot Scope Classification Confusion Matrix")
    plt.xlabel("Returned classification")
    plt.ylabel("Expected classification")
    plt.tight_layout()
    plt.savefig(FIGURES_DIR / "chatbot_scope_confusion_matrix.png", dpi=300)
    plt.close()

    print("Chatbot live evaluation completed.")
    print(f"Scope accuracy: {metrics['scope_accuracy']:.4f}")
    print(f"Scope precision: {metrics['scope_precision']:.4f}")
    print(f"Scope recall: {metrics['scope_recall']:.4f}")
    print(f"Scope F1-score: {metrics['scope_f1_score']:.4f}")
    print("Human ratings are still required in chatbot_live_results.csv.")


if __name__ == "__main__":
    main()
