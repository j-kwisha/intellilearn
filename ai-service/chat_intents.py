"""Whole-word intent matching without provider calls or model dependencies."""
import re


OUT_OF_SCOPE_PREFIX = "[OUT_OF_SCOPE]"


def matches_keyword(message, keyword):
    return re.search(r'(?<!\w)' + re.escape(keyword.casefold()) + r'(?!\w)', message.casefold()) is not None


def parse_scope_marker(answer):
    """Return display text and the scope flag from the general-chat marker."""
    text = str(answer or '').strip()
    if text.casefold().startswith(OUT_OF_SCOPE_PREFIX.casefold()):
        return text[len(OUT_OF_SCOPE_PREFIX):].lstrip(' :-\n\t'), False
    return text, True


def material_conversation_response(message, material_title=None):
    """Handle short social messages without running document retrieval.

    Matching is intentionally strict so words such as ``history`` do not get
    mistaken for ``hi`` and genuine questions still use grounded excerpts.
    """
    normalized = re.sub(r'[^\w\s]', ' ', str(message or '').casefold())
    normalized = re.sub(r'\s+', ' ', normalized).strip()
    title = re.sub(r'\s+', ' ', str(material_title or '')).strip()[:120]
    material = f' “{title}”' if title else ' this material'

    if re.fullmatch(r'(hi|hello|hey)( there)?|good (morning|afternoon|evening)', normalized):
        return (
            f'Hello! I can help you study{material}. '
            'Ask me to explain a topic, summarize the readable content, or find a specific term.'
        )

    if re.fullmatch(r'(thanks|thank you|thank you so much|thanks a lot)( that helps| for the help)?', normalized):
        return f"You're welcome! Ask another question whenever you want to continue studying{material}."

    if re.fullmatch(r'(how are you|how are you doing)', normalized):
        return f"I'm ready to help you study{material}. What would you like to understand?"

    if re.fullmatch(r'(what|huh|what do you mean)', normalized):
        return (
            f'I can answer questions about{material}. You can ask for a summary, '
            'an explanation, or a specific topic from the readable content.'
        )

    if (re.fullmatch(r'(no|nope|no thanks|no thank you)', normalized)
            or re.match(r'^no (i m|im|i am) not (asking|telling) you\b', normalized)):
        return f'Understood. Tell me what you would like help with in{material}.'

    if re.fullmatch(r'(who are you|what are you|what is your name|what s your name)', normalized):
        return (
            f"I'm IntelliLearn's material assistant. I use the readable text from{material} "
            'to help explain and review its content.'
        )

    if re.fullmatch(r'(what can you do|can you help me|help|help me)( with (this|the) material)?', normalized):
        return (
            f'I can explain, summarize, and locate topics in the readable text from{material}. '
            'Try asking about a section heading or a specific concept.'
        )

    if re.fullmatch(r'(bye|goodbye|see you|see you later)', normalized):
        return 'Goodbye! You can reopen this assistant whenever you want to continue studying.'

    if re.fullmatch(r'(ok|okay|alright|got it|i understand|nice|great|cool)', normalized):
        return f'Great. Ask me another question whenever you want to continue with{material}.'

    return None
