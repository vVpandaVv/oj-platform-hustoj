<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use OjCodeLab\Support\Worker_Script_Route;

/**
 * Renders the notebook shell. All code execution happens client-side in
 * the browser (Pyodide/WASM) — this handler only hands the page its own
 * REST endpoint and nonce; resources/js/lab.js owns the rest.
 */
final class Lab_Page_Handler implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 {
        $config = array(
            'restUrl' => esc_url_raw(rest_url('oj-code-lab/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
            'editor' => Runtime_Bridge::editor_config(),
            // Served through WordPress (Support\Worker_Script_Route), not
            // as a static file — a static file can't carry the
            // Cross-Origin-Resource-Policy header this Worker script needs
            // once Cross_Origin_Isolation turns on COEP:require-corp for
            // this page (confirmed as a real bug on a live install: without
            // it, `new Worker(...)` silently never loads).
            'workerUrl' => esc_url_raw(Worker_Script_Route::url()),
        );

        ob_start();
        ?>
        <div class="ocl-lab ojp-workspace ojp-workspace--editor" data-ui-rebuild="20261204" data-ocl-lab data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>">
            <?php Notebook_Shell::toolbar(); ?>
            <?php Notebook_Shell::workspace(); ?>
        </div>
        <?php

        return Page_Response::console(__('코드 실습실', 'oj-code-lab'), (string) ob_get_clean());
    }
}
