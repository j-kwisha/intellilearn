# Learning Analytics Method Revision

## Decision

Random Forest is no longer used by the production application to classify students as at risk. The earlier experiments remain in `ai-service/evaluation/` as historical pilot work, but their confusion matrices must not be described as real-world validation.

## Why Random Forest was removed

- The original training file contained only 20 records.
- The expanded 80-record evaluation was synthetic. It represented seeded demonstration accounts, not independently observed student outcomes.
- Several expanded features were constant or mechanically derived from the seeded assessment data, so high test scores could overstate generalization.
- There was no defensible external ground-truth label for “at risk.” A classifier cannot be validated when its target label is not independently established.
- A risk probability could imply a level of certainty the available data cannot support.

## Replacement method

The deployed dashboard uses descriptive learning analytics:

1. **Module completion:** completed published modules divided by published modules, multiplied by 100.
2. **Assessment performance:** mean of the student’s best graded percentage for each published assessment.
3. **Login activity:** recorded successful login events during the latest 14 days, plus the last-login timestamp.
4. **Progress visualization:** a line graph displays module completion and assessment performance in lesson order.
5. **Performance support:** transparent rules identify incomplete modules and graded module averages below 75%. The LLM converts those facts and readable module excerpts into a short improvement plan. Laravel supplies a deterministic plan when the provider is unavailable.

These outputs monitor recorded behavior. They do not predict failure or assign an at-risk class.

## Evaluation plan

### Descriptive calculations

Use controlled cases with known answers. Report exact agreement and, when using larger fixtures, mean absolute error between expected and produced percentages. `evaluate_progress_analytics.py` provides the reproducible controlled check.

### Recommendation triggers

Create labeled cases describing whether follow-up is required. Report precision, recall, and F1 for the transparent trigger (`score < 75` or an incomplete module). These metrics evaluate rule detection, not a predictive AI model.

### LLM recommendations

Use at least two human reviewers and a fixed rubric. Rate each output from 1–5 for:

- grounding in the supplied student and module data;
- relevance to the identified module or weakness;
- actionability of the proposed next step;
- factual consistency with readable course material;
- absence of invented scores, activities, or lesson facts.

Report the mean per criterion, overall mean, invalid-output rate, and inter-rater agreement. Keep the test prompts, anonymized inputs, raw ratings, and generated outputs as supporting evidence.

## Manuscript wording

Describe Random Forest as an earlier prototype that was reassessed and removed after data-quality review. Describe the final system as descriptive analytics plus grounded generative recommendations. Do not present the old Random Forest confusion matrix as evidence for the final deployed method.
