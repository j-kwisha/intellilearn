import unittest
from chat_intents import material_conversation_response, matches_keyword, parse_scope_marker


class ChatIntentTests(unittest.TestCase):
    def test_greetings_do_not_match_inside_document_requests(self):
        for message in ['I need you to summarize this', 'Explain the history of computing', 'Which slide covers privacy?']:
            for keyword in ['hi', 'hey', 'hello']:
                with self.subTest(message=message, keyword=keyword):
                    self.assertFalse(matches_keyword(message, keyword))

    def test_real_greetings_and_phrases_match_with_punctuation(self):
        for message, keyword in [('Hi!', 'hi'), ('HELLO there', 'hello'), ('Good morning!', 'good morning'), ('What is TCP/IP?', 'tcp/ip')]:
            self.assertTrue(matches_keyword(message, keyword))

    def test_short_keywords_do_not_match_inside_other_words(self):
        self.assertFalse(matches_keyword('Explain cybersecurity and privacy.', 'ty'))
        self.assertFalse(matches_keyword('Show the programming framework.', 'ram'))
        self.assertTrue(matches_keyword('Thanks, that helps.', 'thanks'))

    def test_scope_marker_is_removed_and_sets_false(self):
        text, in_scope = parse_scope_marker('[OUT_OF_SCOPE] This is outside my educational coverage.')
        self.assertEqual(text, 'This is outside my educational coverage.')
        self.assertFalse(in_scope)

    def test_regular_answers_remain_in_scope(self):
        text, in_scope = parse_scope_marker('A confusion matrix summarizes classification outcomes.')
        self.assertEqual(text, 'A confusion matrix summarizes classification outcomes.')
        self.assertTrue(in_scope)

    def test_material_chat_handles_short_conversation_without_retrieval(self):
        response = material_conversation_response('Hi!', 'Lesson 1')
        self.assertIn('Lesson 1', response)
        self.assertIn('explain', response)
        self.assertIn('Lesson 1', material_conversation_response("hello'", 'Lesson 1'))
        self.assertIn('Lesson 1', material_conversation_response('Hello\u2019', 'Lesson 1'))
        self.assertIn("You're welcome", material_conversation_response('Thanks, that helps.'))
        self.assertIn('ask for a summary', material_conversation_response('What?'))
        self.assertIn('Understood', material_conversation_response("No, I'm not telling you to do something."))
        self.assertIn("IntelliLearn's material assistant", material_conversation_response('Who are you?'))
        self.assertIn('Ask me another question', material_conversation_response('Okay.'))

    def test_material_questions_still_use_grounded_retrieval(self):
        for message in [
            'Explain the history of computing.',
            'Which slide discusses privacy?',
            'Summarize the available excerpts.',
        ]:
            with self.subTest(message=message):
                self.assertIsNone(material_conversation_response(message, 'Lesson 1'))


if __name__ == '__main__':
    unittest.main()
