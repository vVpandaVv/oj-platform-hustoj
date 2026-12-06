<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use RuntimeException;

/**
 * Source provider registered with OJ AI Dashboard's common assessment API.
 * Called on request, before and after the queued run and on every result
 * read, possibly from WP-Cron without a login session: it re-checks the
 * given actor's evaluate right for the learner's class/group each time and
 * builds the input only from the stored, immutable submission snapshot.
 */
final class Ai_Assessment_Source {
    public function version(): string {
        return '1.0';
    }

    /** @return array<string, mixed> */
    public function snapshot(string $source_id, int $actor): array {
        $id = Ai_Evidence::submission_id($source_id);
        if (null === $id || $actor < 1) {
            throw new RuntimeException('assessment_source_unavailable');
        }
        $submission = Submission_Repository::find_with_snapshot($id);
        if (! is_array($submission)) {
            throw new RuntimeException('assessment_source_unavailable');
        }
        $project = Project_Repository::find_by_id($submission['projectId']);
        if (! is_array($project) || 'assignment' !== $project['kind']) {
            throw new RuntimeException('assessment_source_unavailable');
        }
        $allowed = Project_Access::authorize($project, $actor, Project_Access::EVALUATE, $submission['userId']);
        if (is_wp_error($allowed)) {
            throw new RuntimeException('assessment_source_unavailable');
        }
        return Ai_Evidence::build($project, $submission, Ai_Assessment::supports_levels(Ai_Assessment::gateway()))['evidence'];
    }
}
