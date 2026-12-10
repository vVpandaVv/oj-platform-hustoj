<?php
declare(strict_types=1);

namespace TeachingTools\Sessions;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentProblemsV1;
use DomainException;
use TeachingTools\Support\Capabilities;

final class Assessment_Designs
{
    private const TOOLS = ['quiz', 'timeattack'];

    public static function controls(string $tool): void
    {
        $sharing=function_exists('has_action')&&has_action('oj_assessment_share_upload_button');
        if (!$sharing&&!Participation::gateway()) return;
        echo '<div class="htt-assessment-designs" role="group" aria-label="평가 불러오기와 저장" data-assessment-designs><label>내 평가 <select class="ojp-select" aria-label="저장된 평가"></select></label>'
            .'<label>평가 제목 <input class="ojp-input" maxlength="200" type="text"></label>'
            .'<button type="button" class="ojp-button" data-design-save>새 평가로 저장</button>'
            .'<button type="button" class="ojp-button" data-design-download disabled'.(!$sharing?' hidden':'').'>평가 다운로드</button>';
        if($sharing)do_action('oj_assessment_share_upload_button', 'teaching-tools-'.$tool);
        echo '</div>';
        if(Participation::gateway())echo '<div class="ojp-field"><label><input class="ojp-input" type="checkbox" data-participation-assessment disabled>평가 참여 규칙 적용</label><p class="ojp-footnote">내 평가를 선택하고 그룹에 배정할 때 적용합니다. 일반 도구 활동은 바꾸지 않습니다.</p><div data-htt-participation-settings hidden></div></div>';
    }

    public static function register(): void
    {
        add_filter('oj_assessment_share_providers_v2', [self::class,'providers']);
        add_action('rest_api_init', static function (): void {
            register_rest_route('teaching-tools/v1', '/assessment-designs/(?P<tool>quiz|timeattack)', [
                ['methods'=>'GET', 'permission_callback'=>[Capabilities::class,'can_host'], 'callback'=>[self::class,'listing']],
                ['methods'=>'POST', 'permission_callback'=>[Capabilities::class,'can_host'], 'callback'=>[self::class,'save']],
            ]);
        });
    }

    public static function providers(array $providers): array
    {
        foreach (self::TOOLS as $tool) {
            $providers['teaching-tools-'.$tool] = [
                'can_import'=>static fn(int $actor): bool => $actor === get_current_user_id() && Capabilities::can_host(),
                'workspace_provider'=>'teaching-tools',
                'from_workspace'=>static function(int $actor, string $ref) use ($tool): ?string {
                    if ($actor !== get_current_user_id() || !Capabilities::can_host()) return null;
                    if (preg_match('/^design:'.$tool.':([a-f0-9]{32})$/D', $ref, $m)) return $m[1];
                    if (!preg_match('/^session:([1-9][0-9]{0,17}):g:([1-9][0-9]{0,17})$/D', $ref, $m)) return null;
                    $row = Tool_Session_Repository::find((int)$m[1]);
                    if (!$row || $row['tool_type'] !== $tool || (int)$row['owner_user_id'] !== $actor
                        || $row['context_type'] !== 'group' || $row['context_id'] !== 'group:'.$m[2]) return null;
                    $gateway = \TeachingTools\Addon\Seating\Runtime_Bridge::contexts();
                    $access = $gateway?->authorize(new \CodingPanda\OjPlatform\AddonApi\V1\AddonContextAccessRequestV1($actor,'group',$row['context_id'],'report'));
                    return $access?->isAllowed() && $access->snapshot()?->lifecycleState() === 'active' ? $ref : null;
                },
                'to_workspace'=>static fn(int $actor,array $result): string => 'design:'.$tool.':'.$result['ref'],
                'export'=>static function (int $actor, string $ref) use ($tool): array {
                    if (str_starts_with($ref, 'session:')) {
                        $provider = self::providers([])['teaching-tools-'.$tool];
                        if (!$provider['from_workspace']($actor,$ref)) throw new DomainException('연결된 활동을 공유할 권한이 없습니다.');
                        $row = Tool_Session_Repository::find((int)explode(':',$ref)[1]);
                        $saved = json_decode($row['share_definition'] ?? '',true);
                        if ($saved === null && $tool === 'quiz') {
                            $saved = self::sessionDefinition($tool, $row['mode'], json_decode($row['state'],true) ?: []);
                        }
                        if ($saved === null) throw new DomainException('이전 활동의 시작 설정을 확인할 수 없습니다. 저장한 평가를 연결해 주세요.');
                        $stored = self::checked($tool, $saved);
                    } else {
                        $stored = self::one($actor, $tool, $ref);
                    }
                    $files = [];
                    $problems = $tool === 'timeattack' ? array_column($stored['problems'], 'problemId') : [];
                    return ['title'=>$stored['title'], 'definition'=>['settings'=>$stored,
                        'problems'=>AddonAssessmentProblemsV1::export($actor, $problems, $files)], 'files'=>$files];
                },
                'import'=>static function (int $actor, array $definition, array $files) use ($tool): array {
                    $data = self::checked($tool, $definition['settings'] ?? []);
                    $expected = $tool === 'timeattack' ? array_column($data['problems'], 'problemId') : [];
                    $map = AddonAssessmentProblemsV1::restore($actor, $expected, $definition['problems'] ?? [], $files);
                    if ($files) throw new DomainException('연결되지 않은 교실 도구 자료가 있습니다.');
                    if ($tool === 'timeattack') {
                        foreach ($data['problems'] as &$problem) $problem['problemId'] = $map[$problem['problemId']];
                        unset($problem);
                    }
                    $ref = self::insert($actor, $tool, $data);
                    return ['ref'=>$ref,'url'=>add_query_arg('design', $ref, home_url('/oj-console/addons/teaching-tools/'.$tool))];
                },
            ];
        }
        $providers['teaching-tools-lesson'] = [
            'can_import'=>static fn(int $actor): bool => $actor === get_current_user_id() && Capabilities::can_host(),
            'export'=>static function (int $actor,string $ref): array {
                $row = Lesson_Template_Repository::find((int)$ref, $actor);
                if (!$row) throw new DomainException('본인이 저장한 수업안을 선택해 주세요.');
                $steps = self::steps(json_decode($row['steps'], true, flags: JSON_THROW_ON_ERROR));
                $links = []; $files = [];
                foreach (array_unique(array_column($steps, 'activity')) as $link) {
                    [$tool, $id] = explode(':', $link);
                    $child = (self::providers([])['teaching-tools-'.$tool]['export'])($actor,$id);
                    $links[$link] = $child['definition'];
                    foreach ($child['files'] as $path=>$bytes) $files['activities/'.$tool.'/'.$id.'/'.$path] = $bytes;
                }
                return ['title'=>$row['name'], 'definition'=>['title'=>$row['name'],'steps'=>$steps,'activities'=>$links],'files'=>$files];
            },
            'import'=>static function (int $actor,array $d,array $files): array {
                if (!self::text($d['title'] ?? null,120)) throw new DomainException('수업안 제목과 자료를 확인해 주세요.');
                $steps = self::steps($d['steps'] ?? null);
                $activities = $d['activities'] ?? [];
                $expected = array_unique(array_column($steps,'activity'));
                if (!is_array($activities) || array_diff($expected,array_keys($activities)) || array_diff(array_keys($activities),$expected))
                    throw new DomainException('수업 단계에 필요한 평가 원본을 확인해 주세요.');
                $refs = [];
                foreach ($expected as $link) {
                    [$tool, $id] = explode(':', $link);
                    $assets = []; $prefix = 'activities/'.$tool.'/'.$id.'/';
                    foreach ($files as $path=>$bytes) if (str_starts_with($path,$prefix)) {
                        $assets[substr($path,strlen($prefix))] = $bytes; unset($files[$path]);
                    }
                    $child = (self::providers([])['teaching-tools-'.$tool]['import'])($actor,$activities[$link],$assets);
                    $refs[$link] = $tool.':'.$child['ref'];
                }
                if ($files) throw new DomainException('수업 단계에 연결되지 않은 자료가 있습니다.');
                foreach ($steps as &$step) if (isset($step['activity'])) $step['activity'] = $refs[$step['activity']];
                unset($step);
                $r = Lesson_Template_Repository::save($actor, $d['title'], $steps);
                if (!$r) throw new DomainException('수업안을 저장하지 못했습니다.');
                return ['ref'=>(string)$r['id'],'url'=>add_query_arg('design',$r['id'],home_url('/oj-console/addons/teaching-tools/operations'))];
            },
        ];
        return $providers;
    }

    /** Keep only the original questions and settings when a live session starts. */
    public static function sessionDefinition(string $tool, string $mode, array $state): ?array
    {
        if (!in_array($tool,self::TOOLS,true)) return null;
        $title = $tool === 'quiz' ? ($state['question'] ?? '') : ($state['problems'][0]['title'] ?? '타임어택');
        if (!is_string($title)) return null;
        $fields = ['title'=>mb_substr($title,0,200), 'mode'=>$mode];
        if ($tool === 'timeattack') {
            $seconds = $state['remainingSeconds'] ?? null;
            if (!is_int($seconds) || $seconds <= 0 || $seconds % 60 !== 0) return null;
            $fields['minutes'] = intdiv($seconds,60);
        }
        try { return self::checked($tool,$fields+$state); }
        catch (DomainException) { return null; }
    }

    public static function matchingDesign(int $actor,string $tool,string $ref,array $settings): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$ref)) return null;
        try { $saved = self::one($actor,$tool,$ref); }
        catch (DomainException) { return null; }
        $original = $saved;
        unset($saved['title'],$saved['mode'],$settings['title'],$settings['mode']);
        ksort($saved);
        ksort($settings);
        return $saved === $settings ? $original : null;
    }

    private static function steps(mixed $steps): array
    {
        if (!is_array($steps) || !array_is_list($steps) || count($steps)>30) throw new DomainException('수업안 단계가 올바르지 않습니다.');
        $result=[];
        foreach ($steps as $step) {
            if (!self::text($step['text']??null,120) || !in_array($step['mode']??null,['explain','solo','pair','group','wrap'],true)
                || !is_int($step['minutes']??null) || $step['minutes']<1 || $step['minutes']>180) throw new DomainException('수업 단계의 내용과 시간을 확인해 주세요.');
            $item=['text'=>$step['text'],'mode'=>$step['mode'],'minutes'=>$step['minutes'],'done'=>false];
            if (isset($step['activity'])) {
                if (!is_string($step['activity']) || !preg_match('/^(quiz|timeattack):[a-f0-9]{32}$/D',$step['activity'])) throw new DomainException('단계에 연결한 평가 번호가 올바르지 않습니다.');
                $item['activity']=$step['activity'];
            }
            $result[]=$item;
        }
        return $result;
    }

    public static function listing(\WP_REST_Request $request): array
    {
        global $wpdb;
        $prefix = self::prefix(get_current_user_id(), $request['tool']);
        $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id DESC", $wpdb->esc_like($prefix).'%'), ARRAY_A);
        return array_map(static fn(array $r): array => ['ref'=>substr($r['option_name'],strlen($prefix)), 'data'=>json_decode($r['option_value'],true)], $rows);
    }

    public static function save(\WP_REST_Request $request): array|\WP_Error
    {
        try {
            $settings = self::checked($request['tool'], $request->get_json_params());
            return ['ref'=>self::insert(get_current_user_id(), $request['tool'], $settings)];
        } catch (DomainException $e) {
            return new \WP_Error('teaching_tools_invalid_design', $e->getMessage(), ['status'=>422]);
        }
    }

    private static function prefix(int $actor, string $tool): string
    {
        if ($actor < 1 || !in_array($tool,self::TOOLS,true)) throw new DomainException('수업 도구를 확인해 주세요.');
        return 'teaching_tools_design_'.$actor.'_'.$tool.'_';
    }

    private static function insert(int $actor,string $tool,array $data): string
    {
        global $wpdb;
        $ref = bin2hex(random_bytes(16));
        if (!$wpdb->insert($wpdb->options, ['option_name'=>self::prefix($actor,$tool).$ref,
            'option_value'=>wp_json_encode($data),'autoload'=>'no'])) throw new DomainException('평가 설계를 저장하지 못했습니다.');
        return $ref;
    }

    public static function one(int $actor,string $tool,string $ref): array
    {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::prefix($actor,$tool).$ref));
        if (!is_string($raw)) throw new DomainException('본인이 저장한 평가를 선택해 주세요.');
        return self::checked($tool, json_decode($raw,true));
    }

    private static function text(mixed $v,int $max): bool
    {
        return is_string($v) && trim($v) !== '' && mb_strlen($v) <= $max;
    }

    public static function checked(string $tool,mixed $s): array
    {
        if (!is_array($s) || !self::text($s['title']??null,200)) throw new DomainException('평가 제목을 확인해 주세요.');
        $mode = $s['mode'] ?? 'solo';
        if (!in_array($mode, ['solo','live'], true)) throw new DomainException('활동 진행 방식을 확인해 주세요.');
        $data=['title'=>$s['title'],'mode'=>$mode];
        if ($tool === 'timeattack') {
            if (!is_int($s['minutes']??null) || $s['minutes']<1 || $s['minutes']>180 || !is_array($s['problems']??null)
                || !array_is_list($s['problems']) || !$s['problems'] || count($s['problems'])>100) throw new DomainException('문제 목록과 제한 시간을 확인해 주세요.');
            $ids=[];
            foreach ($s['problems'] as $p) {
                if (!is_int($p['problemId']??null) || $p['problemId']<1 || isset($ids[$p['problemId']]) || !self::text($p['title']??null,255))
                    throw new DomainException('타임어택에 사용할 문제를 확인해 주세요.');
                $ids[$p['problemId']]=true;
                $data['problems'][]=['problemId'=>$p['problemId'],'title'=>$p['title']];
            }
            return $data+['minutes'=>$s['minutes']];
        }
        if ($tool !== 'quiz' || !self::text($s['question']??null,2048) || !in_array($s['responseType']??null,['choice','scale','text','wordcloud','qna'],true)
            || !is_bool($s['moderationRequired']??null) || !is_array($s['blockedWords']??null) || !array_is_list($s['blockedWords']) || count($s['blockedWords'])>50)
            throw new DomainException('빠른 응답의 질문과 응답 유형을 확인해 주세요.');
        foreach ($s['blockedWords'] as $word) if (!self::text($word,120)) throw new DomainException('제한 단어를 확인해 주세요.');
        $data+=array_intersect_key($s,array_flip(['question','responseType','moderationRequired','blockedWords']));
        if ($s['responseType']==='choice') {
            $options=$s['options']??null;
            if (!is_array($options) || !array_is_list($options) || count($options)<2 || count($options)>6
                || !array_key_exists('correctIndex',$s) || ($s['correctIndex']!==null && (!is_int($s['correctIndex']) || !array_key_exists($s['correctIndex'],$options))))
                throw new DomainException('보기와 정답 번호를 확인해 주세요.');
            foreach ($options as $v) if (!self::text($v,500)) throw new DomainException('보기 내용을 확인해 주세요.');
            $data+=['options'=>$options,'correctIndex'=>$s['correctIndex']];
        } elseif ($s['responseType']==='scale') {
            if (($s['scaleMin']??null)!==1 || !in_array($s['scaleMax']??null,[4,5,7,10],true)) throw new DomainException('응답 척도를 확인해 주세요.');
            foreach (['scaleLowLabel','scaleHighLabel'] as $k) if (!is_string($s[$k]??null) || mb_strlen($s[$k])>200) throw new DomainException('척도 설명을 확인해 주세요.');
            $data+=array_intersect_key($s,array_flip(['scaleMin','scaleMax','scaleLowLabel','scaleHighLabel']));
        }
        return $data;
    }
}
