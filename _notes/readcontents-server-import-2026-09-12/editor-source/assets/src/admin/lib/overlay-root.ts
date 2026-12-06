const OVERLAY_ROOT_ID = 'contents-editor-overlay-root';

export function getContentsEditorOverlayRoot(): HTMLElement | undefined {
  if (typeof document === 'undefined') {
    return undefined;
  }

  // Menus opened from a native dialog must stay in that top layer.
  // The normal Plate canvas keeps its original external overlay root.
  const dialog = document.querySelector<HTMLDialogElement>('#contents-editor-admin-root dialog[open]');
  if (dialog) {
    const existing = dialog.querySelector<HTMLElement>('[data-contents-dialog-overlay]');
    if (existing) return existing;
    const overlay = document.createElement('div');
    overlay.className = 'ojp-app';
    overlay.setAttribute('data-contents-dialog-overlay', 'true');
    dialog.append(overlay);
    return overlay;
  }

  const existingRoot = document.getElementById(OVERLAY_ROOT_ID);

  if (existingRoot instanceof HTMLElement) {
    existingRoot.classList.add('ojp-app');
    return existingRoot;
  }

  const root = document.createElement('div');
  root.className = 'ojp-app';
  root.id = OVERLAY_ROOT_ID;
  root.setAttribute('data-contents-editor-overlay-root', 'true');
  root.style.position = 'fixed';
  root.style.inset = '0';
  root.style.width = '100%';
  root.style.height = '100%';
  root.style.pointerEvents = 'none';
  document.body.append(root);

  return root;
}
