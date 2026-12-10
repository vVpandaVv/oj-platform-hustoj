// The editor owns the navigation, mode switch and save state. Reuse its header
// after mount; the server-owned permissions panel lives outside the React tree.
const root = document.getElementById('contents-editor-admin-root');
const fallback = document.getElementById('rcis-workbar-loading');
if (root && fallback) {
  const anchor = document.createComment('editor workbar');
  const shell = fallback.closest('[data-ojp-workbench-nav], [data-ojp-item-nav]') || fallback;
  shell.before(anchor);
  const command = fallback.querySelector('button');
  const back = shell.querySelector('[data-ojp-return]');
  const views = shell.querySelector(':scope > .ojp-addon-views');
  let slot;
  let identity;
  let mode;
  function sync() {
    const workspace = root.querySelector('[data-contents-workspace]');
    const next = workspace?.dataset.contentsWorkspace;
    if (next !== mode && next === 'lesson' && window.scrollY) window.scrollTo(0, 0);
    mode = next;
    if (slot?.isConnected && identity?.isConnected && [command, views].every(el => !el || el.parentElement === slot) && (!back || back.parentElement === identity)) return;
    const header = workspace?.querySelector(':scope > header');
    identity = header?.querySelector('.ojp-workspace__identity') || header?.firstElementChild;
    slot = header?.querySelector('.ojp-workspace__actions') || header?.firstElementChild;
    if (!slot) {
      if (!shell.isConnected) anchor.after(shell);
      if (back && back.parentElement !== shell) shell.prepend(back);
      if (views && views.parentElement !== shell) shell.append(views);
      if (command && command.parentElement !== fallback) fallback.append(command);
      return;
    }
    header.classList.add('ojp-workbar');
    header.setAttribute('data-ojp-workbar', '');
    if (back) identity.prepend(back);
    if (command) slot.append(command);
    if (views) slot.append(views);
    shell.remove();
  }
  sync();
  new MutationObserver(sync).observe(root, {childList: true, subtree: true, attributes: true, attributeFilter: ['data-contents-workspace']});
}
