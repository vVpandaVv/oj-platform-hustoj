<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Rest;

use OjCodeLab\Database\Installer;
use OjCodeLab\Rest\Controllers\Contexts_Controller;
use OjCodeLab\Rest\Controllers\Dataset_Controller;
use OjCodeLab\Rest\Controllers\Notebook_Controller;
use OjCodeLab\Rest\Controllers\Project_Student_Controller;
use OjCodeLab\Rest\Controllers\Project_Teacher_Controller;
use OjCodeLab\Rest\Controllers\Roster_Controller;
use OjCodeLab\Rest\Controllers\Settings_Controller;

final class Api {
    /** After REST permissions, before running even a read handler that may fill a cache. */
    public static function guard_storage($result, $request, $route, $handler) {
        if ($result === null && str_starts_with($route, '/oj-code-lab/v1/') && ! Installer::storage_ready()) {
            return new \WP_Error('oj_code_lab_schema_unavailable', '코드랩 저장소를 확인할 수 없습니다.', array('status' => 503));
        }
        return $result;
    }

    public static function register_routes(): void {
        Notebook_Controller::register_routes();
        Contexts_Controller::register_routes();
        Roster_Controller::register_routes();
        Dataset_Controller::register_routes();
        Settings_Controller::register_routes();
        Project_Teacher_Controller::register_routes();
        Project_Student_Controller::register_routes();
    }
}
