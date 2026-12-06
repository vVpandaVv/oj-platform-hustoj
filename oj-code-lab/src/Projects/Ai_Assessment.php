<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Projects;

use RuntimeException;
use Throwable;

/**
 * Optional AI draft through OJ AI Dashboard's common assessment API (P3).
 *
 * The only coupling is two WordPress filters. When AI Dashboard is not
 * installed or not ready, gateway() returns null and grading stays manual.
 * This addon never queues or calls a model itself: AI Dashboard owns
 * consent, the serial WP-Cron queue, de-duplication and result validation.
 */
final class Ai_Assessment {
    public const GATEWAY_FILTER = 'oj_ai_external_assessment_gateway_v1';
    public const SOURCES_FILTER = 'oj_ai_external_assessment_sources_v1';

    public static function register(): void {
        // Always registered so AI Dashboard's WP-Cron worker can find the source.
        add_filter(self::SOURCES_FILTER, array(__CLASS__, 'add_source'));
    }

    public static function add_source(mixed $sources): mixed {
        if (! is_array($sources)) {
            return $sources;
        }
        $sources[Ai_Evidence::SOURCE] = new Ai_Assessment_Source();
        return $sources;
    }

    /** Whether the gateway accepts fixed rubric levels (AI Dashboard 1.2.31+). */
    public static function supports_levels(?object $api): bool {
        if (null === $api) {
            return false;
        }
        try {
            return in_array(Ai_Evidence::LEVELS, (array) $api->contracts(), true);
        } catch (Throwable) {
            return false;
        }
    }

    /** The common gateway when it supports text-answer evidence, otherwise null. */
    public static function gateway(): ?object {
        $api = apply_filters(self::GATEWAY_FILTER, null);
        if (! is_object($api) || ! method_exists($api, 'contracts') || ! method_exists($api, 'status') || ! method_exists($api, 'enqueue')) {
            return null;
        }
        try {
            return in_array(Ai_Evidence::SCHEMA, (array) $api->contracts(), true) ? $api : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $project
     * @param array<string, mixed> $submission Including snapshot.
     * @return array<string, mixed>
     */
    public static function status(array $project, array $submission, int $actor): array {
        return self::call($project, $submission, $actor, null);
    }

    /**
     * @param array<string, mixed> $project
     * @param array<string, mixed> $submission Including snapshot.
     * @param array<string, mixed> $consent {approved: true, routingFingerprint: string}
     * @return array<string, mixed>
     */
    public static function enqueue(array $project, array $submission, int $actor, array $consent): array {
        return self::call($project, $submission, $actor, array(
            'approved' => true === ($consent['approved'] ?? null),
            'routingFingerprint' => is_string($consent['routingFingerprint'] ?? null) ? $consent['routingFingerprint'] : '',
        ));
    }

    /** @return array<string, mixed> */
    private static function call(array $project, array $submission, int $actor, ?array $consent): array {
        $api = self::gateway();
        if (null === $api) {
            return array('installed' => false, 'reason' => 'not_installed');
        }
        try {
            $built = Ai_Evidence::build($project, $submission, self::supports_levels($api));
        } catch (RuntimeException $error) {
            return array('installed' => true, 'reason' => $error->getMessage());
        }
        $source_id = Ai_Evidence::source_id((int) $submission['id']);
        try {
            $reply = null === $consent
                ? $api->status(Ai_Evidence::SOURCE, $source_id, $actor)
                : $api->enqueue(Ai_Evidence::SOURCE, $source_id, $actor, $consent);
        } catch (Throwable) {
            return array('installed' => true, 'reason' => 'gateway_failed');
        }
        $reply = is_array($reply) ? $reply : array();
        $result = is_array($reply['result'] ?? null) ? $reply['result'] : null;
        $state = is_string($result['state'] ?? null) ? $result['state'] : null;
        return array(
            'installed' => true,
            'reason' => '',
            'routingReady' => true === ($reply['available'] ?? false),
            'code' => is_string($reply['code'] ?? null) ? $reply['code'] : '',
            'consentFingerprint' => is_string($reply['consent_fingerprint'] ?? null) ? $reply['consent_fingerprint'] : '',
            'run' => null === $result ? null : array(
                'state' => $state,
                'errorCode' => is_string($result['error_code'] ?? null) ? $result['error_code'] : '',
                'createdAt' => $result['created_at'] ?? null,
            ),
            'draft' => in_array($state, array('ready', 'needs_review'), true) && is_array($result['criteria'] ?? null)
                ? Ai_Evidence::suggest($project['rubric'], $result) : null,
            'sent' => $built['notes'],
        );
    }
}
