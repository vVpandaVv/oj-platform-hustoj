# Plate Whole Editor Runtime

<!-- HARNESS: plate-whole-editor-runtime -->

This folder contains the physically merged Plate template editor source tree used by the worksheet module.

The runtime contract keeps these layers together:

- `PlateProvider`
- `EditorShell`
- `Toolbar`
- `FloatingToolbar`
- `SlashMenu`
- `ContextMenu`
- `PortalRoot`

Custom worksheet response blocks, schema extraction, REST persistence, and template import/export are extension layers. They must not replace the whole editor structure with separately assembled Plate packages.

The official Vite build scopes every emitted CSS selector to `.hws-editor-scope`
after CSS emission. Editor roots, the response inspector, Radix/Ariakit portals
and Excalidraw's own modal portal share that boundary. Document-root variables
and preflight resets are local to it; keyframes and font declarations remain
intact. `scripts/check-editor-css-boundary.mjs` checks the whole generated sheet,
and `scripts/e2e-editor-css-boundary.mjs` verifies outside host controls are
unchanged and the actual ten-kind response menu retains its portal styles and
keyboard close/focus behavior. Never repair this boundary by adding global
override styles after the editor bundle.

`licenses/dash.all.min.js.LICENSE.txt` preserves the exact existing notice from
source snapshot `ee18cac9fe57bcc8fb1d05f248f9dacf4c025731`. The build emits it into
the builder folder so `emptyOutDir` cannot silently remove the notice again.
This preserves historical attribution; the full dependency inventory remains
in `resources/assets/legal/editor` and does not assert that every historical
dependency is present in the current compiled bundle.
