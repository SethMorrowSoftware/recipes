// public_html/assets/js/markdown.js
// Tiny, XSS-safe markdown renderer shared by the /chat page (chat.js) and the
// floating AI panel (ai.js). Two rules keep it safe against model- or
// web-search-sourced content:
//   1. escapeHtml() runs FIRST and escapes quotes too (" and '), so a crafted
//      link URL can't break out of the href attribute (e.g.
//      `[x](https://e.com/"onmouseover="alert(1))`).
//   2. The link rule only emits http(s) URLs — never javascript:/data:.
// Keeping a single implementation here avoids the drift that previously left
// chat.js's escapeHtml missing the quote-escaping that ai.js already had.

export function escapeHtml(s) {
  return String(s ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

// Tiny markdown: bold, italics, inline/fenced code, links, lists, line breaks.
// Always escapes HTML before applying any markup.
export function renderMarkdown(text) {
  let s = escapeHtml(String(text || ''));

  // Fenced code blocks
  s = s.replace(/```([\s\S]*?)```/g, (_, code) => `<pre><code>${code.trim()}</code></pre>`);
  // Inline code
  s = s.replace(/`([^`]+)`/g, '<code>$1</code>');
  // Bold + italic
  s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
  s = s.replace(/(^|[^*])\*([^*]+)\*/g, '$1<em>$2</em>');
  // Links [text](url) — http(s) only; quotes are already escaped above.
  s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
  // Bulleted lists (- or *)
  s = s.replace(/(^|\n)([-*] .+(?:\n[-*] .+)*)/g, (m, lead, block) => {
    const items = block.split('\n').map(l => `<li>${l.replace(/^[-*] /, '')}</li>`).join('');
    return `${lead}<ul>${items}</ul>`;
  });
  // Numbered lists
  s = s.replace(/(^|\n)(\d+\. .+(?:\n\d+\. .+)*)/g, (m, lead, block) => {
    const items = block.split('\n').map(l => `<li>${l.replace(/^\d+\. /, '')}</li>`).join('');
    return `${lead}<ol>${items}</ol>`;
  });
  // Paragraph breaks
  s = s.replace(/\n{2,}/g, '</p><p>');
  s = s.replace(/\n/g, '<br>');
  return `<p>${s}</p>`;
}
