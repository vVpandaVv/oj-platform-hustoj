<?php
declare(strict_types=1);
namespace FocusTracker\Rest\Controllers;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use FocusTracker\Addon\Context_Resolver;
use FocusTracker\Database\Activity_Repository as Activities;
use FocusTracker\Database\Teacher_Journal as Journal;
use FocusTracker\Privacy\Privacy_Guard;
use FocusTracker\Reporting\Observation_Evidence as Evidence;
use FocusTracker\Support\Capabilities;
use WP_Error;
use WP_REST_Request;

final class Teacher_Journal_Controller {
    public const JOB = 'focus_tracker_prepare_observation_journal';

    private static function error(string $message, int $status): WP_Error {
        return new WP_Error('focus_tracker_journal_' . $status, $message, ['status' => $status]);
    }

    public static function register_routes(): void {
        register_rest_route('focus-tracker/v1', '/activities/(?P<id>\d+)/teacher-journal', [
            'methods' => 'POST', 'callback' => [self::class, 'handle'], 'permission_callback' => [self::class, 'allowed'],
        ]);
    }

    public static function allowed(): bool|WP_Error {
        return Capabilities::can_manage() && Capabilities::can_view() ? true : self::error('교사 기록 권한이 없습니다.', 403);
    }

    public static function handle(WP_REST_Request $request): mixed {
        $allowed = self::allowed();
        if ($allowed !== true) { return $allowed; }
        $input = $request->get_json_params();
        if (!is_array($input) || !in_array($input['action'] ?? '', ['open','draft','save','settings','approve','include','exclude','withdraw','download'], true)) {
            return self::error('기록 작업을 확인하세요.', 400);
        }
        $id = (int) $request->get_param('id');
        $result = self::run($id, get_current_user_id(), $input);
        if (is_wp_error($result)) { return $result; }
        if ($input['action'] === 'settings') { self::schedule($id); }
        $response = rest_ensure_response($result);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    public static function schedule(int $id): void {
        $activity = Activities::find($id);
        if (!$activity || $activity['status'] === Activities::STATUS_DELETED) { return; }
        $doc = Journal::read($id, 0);
        if (empty($doc['settings']['prepare'])) {
            if (wp_next_scheduled(self::JOB, [$id])) { wp_clear_scheduled_hook(self::JOB, [$id]); }
            return;
        }
        $when = max(time() + 1, strtotime($activity['ends_at'] . ' UTC'));
        $existing = wp_next_scheduled(self::JOB, [$id]);
        if (!$existing || $existing > $when) {
            if ($existing) { wp_clear_scheduled_hook(self::JOB, [$id]); }
            wp_schedule_single_event($when, self::JOB, [$id]);
        }
    }

    public static function prepare(int $id, int $after = 0): void {
        $a = Activities::find($id);
        if (!$a || $a['status'] === Activities::STATUS_DELETED || !class_exists(AddonCapabilityKeyV1::class)) { return; }
        foreach ([Capabilities::VIEW, Capabilities::MANAGE] as $cap) {
            if (!user_can($a['owner_user_id'], AddonCapabilityKeyV1::wordpress($cap))) { return; }
        }
        if (Activities::effective_status($a) !== Activities::STATUS_CLOSED) { self::schedule($id); return; }
        $result = self::run($id, $a['owner_user_id'], ['action' => 'prepare', 'after' => $after]);
        if (is_wp_error($result) && ($result->get_error_data()['status'] ?? 0) === 503) {
            wp_schedule_single_event(time() + 300, self::JOB, [$id, $after]);
        } elseif (is_array($result) && !empty($result['next'])) {
            wp_schedule_single_event(time() + 1, self::JOB, [$id, $result['next']]);
        }
    }

    private static function run(int $id, int $actor, array $input): mixed {
        $a = Activities::find($id);
        if (!$a || $a['status'] === Activities::STATUS_DELETED || $a['owner_user_id'] !== $actor) { return self::error('담당 활동이 아닙니다.', 403); }
        $rev = Context_Resolver::authorize($actor, $a['context_type'], $a['context_id'], Context_Resolver::OPERATION_REPORT);
        if ($rev === null) { return self::error('현재 배포를 열 수 없습니다.', 403); }
        $members = Context_Resolver::list_all_learner_ids($actor, $a['context_type'], $a['context_id'], $rev);
        sort($members, SORT_NUMERIC);
        $student = $input['student'] ?? 0;
        if (!is_int($student) || !$members || ($student !== 0 && !in_array($student, $members, true))) {
            return self::error('현재 배포 명단을 확인할 수 없습니다.', 403);
        }
        // Keep raw observation reconstruction and learner lock sets bounded in cron workers.
        $next = 0;
        if ($input['action'] === 'prepare') {
            $remaining = array_values(array_filter($members, static fn ($uid) => $uid > $input['after']));
            $members = array_slice($remaining, 0, 12);
            if (count($remaining) > count($members)) { $next = end($members); }
        }
        return Privacy_Guard::run_many($student ? [$student] : $members, static function () use ($id, $actor, $members, $student, $input, $next) {
            $a = Activities::find($id, true);
            if (!$a || $a['owner_user_id'] !== $actor || $a['status'] === Activities::STATUS_DELETED) { return self::error('담당 활동이 아닙니다.', 403); }
            $group = Journal::read($id, 0) + ['settings' => Evidence::DEFAULTS, 'report' => '', 'scope' => ''];
            $action = $input['action'];
            if ($student) { return self::student($a, $student, $input, $group['settings']); }
            $cutoffs = Privacy_Guard::cutoffs($members);
            if (in_array(PHP_INT_MAX, $cutoffs, true)) { return self::error('보호 상태를 확인하지 못했습니다.', 503); }
            $binding = hash('sha256', wp_json_encode([$members, $cutoffs]));
            if (!in_array($action, ['open','download','draft','prepare'], true)
                && (($input['revision'] ?? null) !== $group['revision'] || ($input['scope'] ?? '') !== $binding)) { return self::conflict(); }
            if ($action === 'settings') {
                $settings = Evidence::settings($input['settings'] ?? null);
                if ($settings === null) { return self::error('사용 근거와 작성 방향을 확인하세요.', 400); }
                $group['settings'] = $settings;
                $group = Journal::write($id, 0, $group);
            } elseif ($action === 'save') {
                if (!self::valid_text($input['text'] ?? null, 100000)) { return self::error('보고서 내용을 확인하세요.', 400); }
                $group['scope'] = $binding;
                $group['report'] = trim($input['text']);
                $group = Journal::write($id, 0, $group, $members);
            } elseif (!in_array($action, ['open','draft','download','prepare'], true)) { return self::error('학생을 선택하세요.', 400); }
            $saved = $group['scope'] === $binding ? $group['report'] : '';
            if ($action === 'download' && $saved === '') { return self::error('현재 명단의 보고서를 먼저 저장하세요.', 409); }
            $included = $facts = [];
            $count = 0;
            $auto = $action === 'prepare' && $group['settings']['prepare'] && Activities::effective_status($a) === Activities::STATUS_CLOSED;
            if ($action === 'prepare' && !$auto) { return []; }
            foreach ($members as $uid) {
                $note = Journal::read($id, $uid);
                if ($action !== 'draft' && !($note['included'] ?? false) && !($auto && !$note['revision'])) { continue; }
                $timeline = Scores_Controller::observation($a, $uid);
                if ($timeline['dataStatus'] === 'unavailable') { return self::error('관측 원본을 확인할 수 없습니다. 다시 시도하세요.', 503); }
                $current = Evidence::project($timeline, $group['settings']);
                if ($auto && !$note['revision'] && $current['hash'] !== '') {
                    $note = self::store_draft($id, $uid, $note, $current, $group['settings'], $current['text']);
                }
                $name = (get_userdata($uid)->display_name ?? ('학생 #' . $uid));
                if ($action === 'draft' && $current['hash'] !== '') {
                    ++$count;
                    if (count($facts) < 40) { $facts[] = $name . ': ' . $current['text']; }
                }
                if (!empty($note['included'])) {
                    $note = self::validate_note($id, $uid, $note, $timeline);
                    if ($note['approved'] && $note['included']) { $included[] = $name . ': ' . $note['text']; }
                }
            }
            if ($action === 'prepare') { return ['next' => $next]; }
            $draft = $a['name'] . "\n명단 " . count($members) . '명 · 선택 근거가 있는 학생 ' . $count . "명\n" . implode("\n", $facts);
            if ($count > count($facts)) { $draft .= "\n앞 40명만 발췌"; }
            return ['revision' => $group['revision'], 'scope' => $binding, 'settings' => $group['settings'], 'text' => $saved,
                'included' => $included, 'draft' => $action === 'draft' ? $draft : '',
                'download' => $action === 'download' ? $a['name'] . " · 교사 전용\n" . $saved . "\n\n포함한 특기사항\n" . implode("\n", $included) : ''];
        });
    }

    private static function validate_note(int $id, int $uid, array $note, array $timeline): array {
        if ($note['revision'] && empty($note['stale']) && $note['hash'] !== Evidence::project($timeline, $note['settings'])['hash']) {
            $note['approved'] = $note['included'] = false;
            $note['stale'] = true;
            return Journal::write($id, $uid, $note);
        }
        return $note;
    }

    private static function store_draft(int $id, int $uid, array $old, array $source, array $settings, string $text): array {
        return Journal::write($id, $uid, ['revision' => $old['revision'], 'settings' => $settings, 'hash' => $source['hash'],
            'text' => $text, 'approved' => false, 'included' => false, 'stale' => false]);
    }

    private static function student(array $a, int $uid, array $input, array $settings): mixed {
        $id = $a['id'];
        $timeline = Scores_Controller::observation($a, $uid);
        if ($timeline['dataStatus'] === 'unavailable') { return self::error('관측 원본을 확인할 수 없습니다. 다시 시도하세요.', 503); }
        $source = Evidence::project($timeline, $settings);
        $note = self::validate_note($id, $uid, Journal::read($id, $uid), $timeline);
        $closed = Activities::effective_status($a) === Activities::STATUS_CLOSED;
        $action = $input['action'];
        if ($action === 'open' && !$note['revision'] && $closed && $settings['prepare'] && $source['hash'] !== '') {
            $note = self::store_draft($id, $uid, $note, $source, $settings, $source['text']);
        } elseif (!in_array($action, ['open','draft'], true)) {
            if (($input['revision'] ?? null) !== $note['revision']) { return self::conflict(); }
            if ($action === 'save') {
                if (!$closed || !$source['hash'] || ($input['source'] ?? '') !== $source['hash'] || ($input['direction'] ?? '') !== $settings['direction']) { return self::conflict(); }
                if (!self::valid_text($input['text'] ?? null, 4000)) { return self::error('특기사항 내용을 확인하세요.', 400); }
                $note = self::store_draft($id, $uid, $note, $source, $settings, trim($input['text']));
            } else {
                if (!$closed || !$note['revision'] || $note['stale']) { return self::conflict(); }
                switch ($action) {
                    case 'approve': $note['approved'] = true; break;
                    case 'include': if (!$note['approved']) { return self::conflict(); } $note['included'] = true; break;
                    case 'exclude': $note['included'] = false; break;
                    case 'withdraw': $note['approved'] = $note['included'] = false; break;
                    default: return self::error('지원하지 않는 작업입니다.', 400);
                }
                $note = Journal::write($id, $uid, $note);
            }
        }
        return ['revision' => $note['revision'], 'text' => $note['text'] ?? '', 'approved' => $note['approved'] ?? false,
            'included' => $note['included'] ?? false, 'stale' => $note['stale'] ?? false, 'closed' => $closed,
            'source' => $source['hash'], 'direction' => $settings['direction'], 'draft' => $closed ? $source['text'] : '',
            'evidence' => $note['revision'] && empty($note['stale']) ? Evidence::project($timeline, $note['settings'])['text'] : $source['text']];
    }

    private static function valid_text(mixed $text, int $limit): bool {
        return is_string($text) && trim($text) !== '' && strlen($text) <= $limit && preg_match('//u', $text) && !str_contains($text, "\0");
    }

    private static function conflict(): WP_Error { return self::error('근거·명단·저장 상태를 다시 열어 확인하세요.', 409); }
}
