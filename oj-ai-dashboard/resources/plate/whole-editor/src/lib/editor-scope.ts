/** The editor's resets/utilities and design variables never apply to host UI. */
export function scopeEditorElement(element: HTMLElement | null) {
  element?.classList.add('hws-editor-scope');
  return element;
}

export function editorPortalContainer() {
  let host = document.getElementById('ojai-plate-portals');
  if (!host) {
    host = document.createElement('div');
    host.id = 'ojai-plate-portals';
    host.dataset.ojaiPlatePortal = '';
    document.body.appendChild(host);
  }
  return scopeEditorElement(host)!;
}

export function editorComboboxPortal(element: HTMLElement) {
  return scopeEditorElement(element);
}

let portalObserver: MutationObserver | null = null;
const observedPortals = new Set<HTMLElement>();

export function observeEditorPortals() {
  if (portalObserver) return;
  // Excalidraw owns this body portal and rewrites its className when its theme
  // changes. Mark that exact native portal; never classify unrelated Radix/UI.
  const classObserver = new MutationObserver(records => {
    for (const record of records) {
      const element = record.target;
      if (element instanceof HTMLElement && element.matches('.excalidraw-modal-container') && !element.classList.contains('hws-editor-scope')) scopeEditorElement(element);
    }
  });
  const mark = (element: Element) => {
    if (!(element instanceof HTMLElement) || !element.matches('.excalidraw-modal-container')) return;
    scopeEditorElement(element);
    if (!observedPortals.has(element)) {
      observedPortals.add(element);
      classObserver.observe(element, { attributes: true, attributeFilter: ['class'] });
    }
  };
  portalObserver = new MutationObserver(records => {
    let removed = false;
    for (const record of records) {
      record.removedNodes.forEach(node => { if (node instanceof HTMLElement && observedPortals.delete(node)) removed = true; });
      record.addedNodes.forEach(node => { if (node instanceof Element) mark(node); });
    }
    if (removed) {
      classObserver.disconnect();
      observedPortals.forEach(element => classObserver.observe(element, { attributes: true, attributeFilter: ['class'] }));
    }
  });
  document.querySelectorAll<HTMLElement>('.excalidraw-modal-container').forEach(mark);
  portalObserver.observe(document.body, { childList: true });
}
