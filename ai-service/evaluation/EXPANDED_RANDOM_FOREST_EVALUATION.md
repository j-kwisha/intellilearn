# Expanded Random Forest Evaluation

## Purpose

This supplemental evaluation uses the 80 anonymized synthetic student records created for the title-defense demonstration. It keeps the original 20-record pilot intact and does not replace the production model.

## Dataset

- Records: 80 students across four courses
- Outcome labels: 56 not at risk and 24 at risk
- Per course: 14 not at risk and 6 at risk
- Label definition: `at_risk = 1` when the final course remark is `Failed` (overall grade below 75)
- Features: quiz average, login-count proxy, submission rate, and missed tasks
- Personal names, email addresses, and student IDs are excluded

## Results

### Original 20-record model tested on the 80-record dataset

| Metric | Result |
|---|---:|
| Accuracy | 90.00% |
| Precision | 100.00% |
| Recall | 66.67% |
| F1-score | 80.00% |
| Specificity | 100.00% |
| Confusion matrix | TN 56, FP 0, FN 8, TP 16 |

This is the more useful supplemental result because the model was trained before it saw the 80 expanded records. It identified every not-at-risk record correctly, but missed 8 of the 24 at-risk records.

### Model retrained and cross-validated on the 80 records

Five-fold stratified cross-validation and leave-one-course-out validation both produced 100% accuracy, precision, recall, F1-score, and specificity. These scores must be interpreted with the dataset limitations below.

## Why the retrained result reached 100%

- The synthetic score ranges do not overlap: at-risk quiz averages range from 47.25% to 67.75%, while not-at-risk quiz averages range from 80.13% to 97.00%.
- All 80 students completed every assessment.
- `login_count` is 1 for every record, `submission_rate` is 1.00 for every record, and `missed_tasks` is 0 for every record.
- The trained model therefore assigned 100% of feature importance to `quiz_avg` and 0% to the other three features.
- Quiz average contributes to the final course grade used to create the outcome label.

The perfect retrained result shows that the implementation can learn the deliberately separated synthetic groups. It does not prove that the classifier will achieve 100% performance on real students.

## Recommended manuscript wording

> A supplemental evaluation was conducted using 80 anonymized synthetic student records from four demonstration courses. The previously trained 20-record Random Forest model achieved 90.00% accuracy, 100.00% precision, 66.67% recall, and an 80.00% F1-score on this expanded dataset. Its confusion matrix contained 56 true negatives, 0 false positives, 8 false negatives, and 16 true positives. When a new Random Forest was trained and evaluated on the 80 records using five-fold stratified cross-validation, it achieved 100% across the reported metrics. However, the expanded dataset was deliberately generated with non-overlapping score ranges, and three of the four features were constant because all students completed every assessment. The expanded result is therefore reported as a synthetic pipeline and consistency test rather than evidence of real-world generalization.

## Files

- Dataset: `data/expanded_80_students.csv`
- Reproducible production exporter: `export_expanded_random_forest_dataset.php`
- Evaluation script: `evaluate_random_forest_expanded.py`
- Complete metrics: `results/rf_expanded_metrics.json`
- Dataset diagnostics: `results/rf_expanded_dataset_diagnostics.json`
- Per-record predictions: `results/rf_expanded_predictions.csv`
- Evaluation comparison: `results/rf_expanded_evaluation_comparison.csv`
- Confusion matrix: `figures/rf_expanded_confusion_matrix.png`
- Feature importance: `figures/rf_expanded_feature_importance.png`
- Score distribution: `figures/rf_expanded_quiz_distribution.png`
