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
