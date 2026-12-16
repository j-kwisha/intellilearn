# IntelliLearn AI Service

FastAPI service providing grounded AI support for the IntelliLearn LMS.

## Production Features

1. **Module material assistant** (`POST /chatbot`) answers from authorized readable lesson content.
2. **Performance improvement plans** (`POST /performance-recommendations`) turn recorded module completion, assessment results, and module excerpts into validated next steps.
3. **Assessment support** generates quiz drafts, essay rubrics, and rubric-grounded essay evaluation.
4. **Rule-based recommendations** (`POST /recommend`) remain available for simple quiz feedback.

The application no longer exposes a Random Forest risk-prediction endpoint. The earlier Random Forest scripts and outputs remain under `evaluation/` as historical pilot evidence. See `evaluation/ANALYTICS_METHOD_REVISION.md` for the reason and the final evaluation plan.

## Setup

1. Create and activate a virtual environment.
2. Run `pip install -r requirements.txt`.
3. Add `GROQ_API_KEY` to `.env`.
4. Start with `uvicorn app:app --reload --port 8001`.

Interactive documentation is available at `http://localhost:8001/docs`.

## Evaluation

Run the revised descriptive-analytics check:

```bash
python evaluation/evaluate_progress_analytics.py
```

Run AI-service unit tests:

```bash
python -m unittest discover -p "test_*.py"
```

The learning analytics shown by Laravel are observed measurements, not predictions: module completion, best graded assessment performance, successful login events, and last-login time. The LLM output is validated and Laravel supplies a deterministic plan during provider outages.
