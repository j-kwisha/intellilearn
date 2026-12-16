import unittest
from performance_recommendations import validate_recommendations


class PerformanceRecommendationValidationTests(unittest.TestCase):
    def test_accepts_grounded_recommendations(self):
        result = validate_recommendations({
            "summary": "Module 2 needs review.", "strengths": ["Module 1 complete"],
            "weaknesses": ["Module 2 assessment"],
            "recommendations": [{"title": "Review Module 2", "reason": "The recorded score is 68%.",
                "action": "Reopen the examples and retry the activity.", "lesson_id": 2}],
        }, [{"id": 1}, {"id": 2}])
        self.assertEqual(result["recommendations"][0]["lesson_id"], 2)

    def test_rejects_unknown_lesson(self):
        with self.assertRaises(ValueError):
            validate_recommendations({"summary": "Review needed.", "strengths": [], "weaknesses": [],
                "recommendations": [{"title": "Review", "reason": "Low score", "action": "Study", "lesson_id": 99}]},
                [{"id": 1}])


if __name__ == "__main__":
    unittest.main()
