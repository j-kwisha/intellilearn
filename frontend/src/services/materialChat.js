// Only actual conversation turns help resolve follow-up questions. Introductory
// messages and request errors are interface state, not evidence about a module.
export function materialChatHistory(messages) {
  if (!Array.isArray(messages)) return [];
  return messages
    .filter(message => message?.includeInHistory === true
      && ['user', 'bot'].includes(message.from) && typeof message.text === 'string')
    .map(message => ({
      role: message.from === 'user' ? 'user' : 'assistant',
      content: message.text.trim().slice(0, 1000),
    }))
    .filter(message => message.content !== '')
    .slice(-6);
}

// Sources are supplied separately by retrieval. Render labels as plain text,
// never as HTML or provider-supplied links, and ignore malformed metadata.
export function materialChatSources(sources) {
  if (!Array.isArray(sources)) return [];
  const labels = sources
    .filter(source => source && typeof source.label === 'string')
    .map(source => [...source.label].filter(character => {
      const code = character.codePointAt(0);
      return code >= 32 && code !== 127;
    }).join('').trim().slice(0, 80))
    .filter(Boolean);
  return [...new Set(labels)].slice(0, 8);
}

// Short social turns do not need document retrieval or an AI-provider call.
// Matching stays strict so a content word such as "history" is not mistaken
// for the greeting "hi".
export function materialConversationResponse(message, materialTitle = '') {
  const normalized = String(message || '')
    .toLocaleLowerCase()
    .replace(/[^\p{L}\p{N}\s]/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  const title = String(materialTitle || '').replace(/\s+/g, ' ').trim().slice(0, 120);
  const material = title ? ` “${title}”` : ' this material';

  if (/^(hi|hello|hey)( there)?$|^good (morning|afternoon|evening)$/.test(normalized)) {
    return `Hello! I can help you study${material}. Ask me to explain a topic, summarize the readable content, or find a specific term.`;
  }
  if (/^(thanks|thank you|thank you so much|thanks a lot)( that helps| for the help)?$/.test(normalized)) {
    return `You're welcome! Ask another question whenever you want to continue studying${material}.`;
  }
  if (/^(how are you|how are you doing)$/.test(normalized)) {
    return `I'm ready to help you study${material}. What would you like to understand?`;
  }
  if (/^(what|huh|what do you mean)$/.test(normalized)) {
    return `I can answer questions about${material}. You can ask for a summary, an explanation, or a specific topic from the readable content.`;
  }
  if (/^(no|nope|no thanks|no thank you)$/.test(normalized)
    || /^no (i m|im|i am) not (asking|telling) you\b/.test(normalized)) {
    return `Understood. Tell me what you would like help with in${material}.`;
  }
  if (/^(who are you|what are you|what is your name|what s your name)$/.test(normalized)) {
    return `I'm IntelliLearn's material assistant. I use the readable text from${material} to help explain and review its content.`;
  }
  if (/^(what can you do|can you help me|help|help me)( with (this|the) material)?$/.test(normalized)) {
    return `I can explain, summarize, and locate topics in the readable text from${material}. Try asking about a section heading or a specific concept.`;
  }
  if (/^(bye|goodbye|see you|see you later)$/.test(normalized)) {
    return 'Goodbye! You can reopen this assistant whenever you want to continue studying.';
  }
  if (/^(ok|okay|alright|got it|i understand|nice|great|cool)$/.test(normalized)) {
    return `Great. Ask me another question whenever you want to continue with${material}.`;
  }
  return null;
}
