import postcss from 'postcss';

const boundary = ':where(.hws-editor-scope, .hws-editor-scope *)';

// Constrain the subject, rather than prefixing the selector: editor root elements,
// nested utilities and portalled nodes all retain their original selector meaning.
function subjectPosition(selector) {
  let quote = '', depth = 0, bracket = 0;
  for (let i = 0; i < selector.length; i += 1) {
    const c = selector[i];
    if (c === '\\') { i += 1; continue; }
    if (quote) { if (c === quote) quote = ''; continue; }
    if (c === '"' || c === "'") { quote = c; continue; }
    if (c === '[') bracket += 1;
    if (c === ']') bracket -= 1;
    if (bracket) continue;
    if (c === '(') depth += 1;
    if (c === ')') depth -= 1;
    if (!depth && c === ':' && (selector[i + 1] === ':' || /^:(?:before|after|first-line|first-letter)(?![-\w])/.test(selector.slice(i)))) return i;
  }
  return selector.length;
}

export function scopeEditorCss(css) {
  const tree = postcss.parse(css);
  tree.walkRules(rule => {
    for (let parent = rule.parent; parent; parent = parent.parent) {
      if (parent.type === 'atrule' && /keyframes$/i.test(parent.name)) return;
    }
    rule.selector = postcss.list.comma(rule.selector).map(original => {
      // Standalone document roots supply editor-local variables/preflight only.
      const selector = /^(?::root|:host|html|body)$/.test(original.trim()) ? '.hws-editor-scope' : original;
      const at = subjectPosition(selector);
      return selector.slice(0, at) + boundary + selector.slice(at);
    }).join(',');
  });
  return tree.toString();
}

export function editorCssBoundary() {
  return {
    name: 'worksheet-editor-css-boundary',
    enforce: 'post',
    generateBundle: {
      order: 'post',
      handler(_options, bundle) {
        let count = 0;
        for (const asset of Object.values(bundle)) {
          if (asset.type === 'asset' && asset.fileName.endsWith('.css')) {
            asset.source = scopeEditorCss(String(asset.source));
            count += 1;
          }
        }
        if (count === 0) throw new Error('Editor stylesheet must exist before its scope boundary is applied.');
      }
    },
  };
}
