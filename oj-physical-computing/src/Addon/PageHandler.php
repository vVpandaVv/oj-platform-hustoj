<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonPageHandlerV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPageResponseV1;
use OjPhysicalComputing\Support\Settings;

final class PageHandler implements AddonPageHandlerV1
{
    public function __construct(private readonly string $mode, private readonly string $section = 'problems', private readonly string $initialView = '')
    {
        if (!in_array($mode, ['teacher', 'student'], true) || !in_array($section, ['problems', 'lessons'], true)
            || !in_array($initialView, ['', 'new', 'samples'], true) || ($initialView === 'new' && ($mode !== 'teacher' || $section !== 'problems'))
            || ($initialView === 'samples' && $section !== 'problems')) {
            throw new \InvalidArgumentException('피지컬 컴퓨팅 화면 구분을 확인해 주세요.');
        }
    }
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1
    {
        $teacher = $this->mode === 'teacher'; $lessons = $this->section === 'lessons';
        $title = $lessons ? '피지컬 컴퓨팅 수업' : '피지컬 컴퓨팅 문제';
        if ($this->initialView === 'new') { $title = '피지컬 컴퓨팅 문제 생성'; }
        if ($this->initialView === 'samples') { $title = '샘플 문제'; }
        $heading = $this->initialView === 'new' ? '문제 생성' : ($this->initialView === 'samples' ? '샘플 문제' : ($lessons ? '수업' : '문제'));
        $routes = method_exists($request, 'navigationUrls') ? $request->navigationUrls() : [];
        $problemPage = $teacher ? 'addon.oj_physical_computing.teacher' : 'addon.oj_physical_computing.learn';
        $lessonPage = $teacher ? 'addon.oj_physical_computing.teacher_lessons' : 'addon.oj_physical_computing.lessons';
        $samplePage = $teacher ? 'addon.oj_physical_computing.teacher_samples' : 'addon.oj_physical_computing.samples';
        $native = true;
        foreach ([$problemPage, $lessonPage] as $route) {
            if (!is_string($routes[$route] ?? null) || $routes[$route] === '') { $native = false; break; }
        }
        $config = htmlspecialchars((string) wp_json_encode(['mode' => $this->mode, 'initialSection' => $this->section, 'initialView' => $this->initialView,
            'chatPageKey'=>$problemPage,
            'nativeNavigation' => $native, 'shellNavigation' => true, 'compactEditor' => true, 'problemMenuUrl' => $routes[$problemPage] ?? '', 'lessonMenuUrl' => $routes[$lessonPage] ?? '',
            'problemPageUrl' => $routes[$problemPage] ?? '', 'lessonPageUrl' => $routes[$lessonPage] ?? '',
            'publicProblemPageUrl' => $routes['addon.oj_physical_computing.learn'] ?? (function_exists('home_url') ? home_url('/oj-addons/oj-physical-computing') : ''),
            'samplePageUrl' => $routes[$samplePage] ?? '', 'sampleMenuUrl' => $routes[$samplePage] ?? '',
            'sampleCatalogUrl' => rest_url('oj-physical-computing/v1/samples'), 'objectiveGrading' => true, 'scoreMax' => 100,
            'createPageUrl' => $teacher ? ($routes['addon.oj_physical_computing.teacher_new'] ?? '') : '',
            'assessmentHubUrl'=>function_exists('home_url')?home_url(($teacher?'/oj-console/addons/oj-physical-computing':'/oj-addons/oj-physical-computing').'/assessments'):'',
            'sharing' => $teacher && \OjPhysicalComputing\Core\Plugin::schools() !== null,
            'restUrl' => rest_url('oj-physical-computing/v1/'), 'nonce' => wp_create_nonce('wp_rest'), 'userId' => get_current_user_id(), 'isAdmin' => \OjPhysicalComputing\Support\PlatformAccess::canConfigure(),
            'simulatorHostUrl' => function_exists('plugins_url') ? plugins_url('resources/simulator/host.html', OJ_PHYSICAL_COMPUTING_FILE) . '?ver=' . rawurlencode(OJ_PHYSICAL_COMPUTING_VERSION) : '',
            'curriculumUrl' => function_exists('plugins_url') ? plugins_url('resources/curriculum/catalog.json', OJ_PHYSICAL_COMPUTING_FILE) : '', 'runnerReady' => Settings::configured(), 'editorUrl' => 'https://makecode.microbit.org/']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $authoring = $this->initialView === 'new';
        // D-011: the page header comes first; the platform draws the local nav right after it.
        $back = $authoring && is_string($routes[$problemPage] ?? null) && $routes[$problemPage] !== ''
            ? '<a class="ojp-back-link ojp-action-link" href="' . $esc($routes[$problemPage]) . '">‹ 문제</a>' : '';
        $createUrl = $routes['addon.oj_physical_computing.teacher_new'] ?? '';
        $actions = $teacher && !$lessons && $this->initialView === '' && is_string($createUrl) && $createUrl !== ''
            ? '<div class="ojp-workspace__actions"><a class="ojp-button ojp-button--primary" href="' . $esc($createUrl) . '" data-mb-create-problem>문제 생성</a></div>' : '';
        // The authoring page is inside one problem: its step bar replaces the local nav (data-ojp-item-nav).
        $banner = $teacher && $this->initialView === 'samples' ? self::sampleBanner(is_string($routes[$samplePage] ?? null) ? $routes[$samplePage] : '') : '';
        $itemNav = $authoring ? '<div class="ojphysical-item-nav" data-ojp-item-nav data-mb-item-nav></div>' : '';
        return AddonPageResponseV1::page($title, '<div class="ojphysical ojp-workspace ojp-workspace--list" data-ui-rebuild="20261204" data-oj-physical-computing data-config="' . $config . '">'
            . '<header class="ojp-workspace__header ojp-page-header ojphysical-page-header ojphysical-workbar"><div class="ojp-workspace__identity">' . $back . '<h1>' . $heading . '</h1>'
            . '</div>' . $actions . '</header>' . $banner . $itemNav . '<p class="ojphysical-status" data-microbit-status role="status" aria-live="polite">불러오는 중…</p>'
            . '<div data-microbit-content></div>'
            . '<noscript><p>JavaScript를 켜면 MakeCode 편집기와 실습 화면을 사용할 수 있습니다.</p></noscript></div>', 'wide', true);
    }
    /** D-013: right under the header of the teacher samples page, where the links come from (school default or own version). */
    private static function sampleBanner(string $pageUrl): string
    {
        $schools = \OjPhysicalComputing\Core\Plugin::schools(); $user = get_current_user_id();
        if ($schools === null || $user < 1) { return ''; }
        $path = $pageUrl !== '' ? (string) wp_parse_url($pageUrl, PHP_URL_PATH) : '';
        try {
            $school = $schools->homeSchoolKey($user);
            $builtIn = \OjPhysicalComputing\Samples\Catalog::mapping(get_option(\OjPhysicalComputing\Samples\Catalog::OPTION, []));
            $note = $schools->isSchoolAdmin($user, $school)
                ? '<p class="ojp-field-help">학교 관리자로서 연결한 샘플은 학교 기본값이 됩니다.</p>'
                : '<p class="ojp-field-help">샘플을 연결하면 내 버전으로 저장되고 학교 기본값은 그대로입니다.</p>';
            return $schools->teacherDefaultBannerHtml($user, \OjPhysicalComputing\Samples\Catalog::SCHOOL_KEY, $school, $builtIn, str_starts_with($path, '/') ? $path : '/oj-console/addons/oj-physical-computing/samples') . $note;
        } catch (\Throwable) { return ''; }
    }
}
