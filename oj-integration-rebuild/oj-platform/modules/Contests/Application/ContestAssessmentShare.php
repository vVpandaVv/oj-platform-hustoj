<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Contests\Application;


use CodingPanda\OjPlatform\Shared\AssessmentDependencies;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use Closure;
use DomainException;

final class ContestAssessmentShare
{
    public function __construct(private readonly ContestService $contests, private readonly ContestJudgeRepository $judge,
        private readonly Closure $withinImport, private readonly Clock $clock, private readonly Closure $login) {}

    public function providers(array $providers): array
    {
        $providers['oj-contest'] = ['can_import'=>$this->contests->canCreate(...), 'export'=>$this->export(...),
            'import'=>fn(int $actor,array $data,array $files):array =>
                ($this->withinImport)(fn() => $this->restore($actor,$data,$files))];
        return $providers;
    }

    public function export(int $actor, string $ref): array
    {
        if (!ctype_digit($ref)) { throw new DomainException('대회 번호를 확인해 주세요.'); }
        $contest = $this->contests->findManaged((int)$ref,$actor);
        $settings = $this->contests->settings($contest->id());
        if (!$this->contests->canConfigure($actor,$contest->id(),$settings)) { throw new DomainException('대회 설정을 공유할 권한이 없습니다.'); }
        $deps = new AssessmentDependencies();
        $files = $items = [];
        foreach ($this->contests->problems($contest->id()) as $i => $problem) {
            $items[] = $deps->export($actor,'oj-problem',(string)$problem->problemId(),$i+1,$files) + ['score'=>$problem->score()];
        }
        $policy = array_intersect_key($settings->snapshot(),array_flip(['approval_required','result_visibility','ranking_visibility',
            'wrong_penalty_points','time_score_percent','partial_score_policy','scoring_policy','ranking_policy','freeze_minutes',
            'blockly_profile_key','allow_ai_feedback','wrong_answer_policy','ip_policy']));
        $data = ['schema'=>1,'title'=>$contest->title(),'description'=>$contest->description(),
            'duration'=>$contest->durationSeconds($this->clock->now()->getTimezone()),'policy'=>$policy,'items'=>$items];
        return ['title'=>$contest->title(),'definition'=>$data,'files'=>$files];
    }

    public function restore(int $actor, array $data, array $files): array
    {
        if (!$this->contests->canCreate($actor) || ($data['schema'] ?? null) !== 1 || !is_int($data['duration'] ?? null)
            || $data['duration'] < 1 || $data['duration'] > 2147483647) { throw new DomainException('대회 설정을 가져올 수 없습니다.'); }
        $deps = new AssessmentDependencies();
        $scores = [];
        foreach (AssessmentDependencies::list($data['items'] ?? null) as $index=>$problem) {
            $id = (int)$deps->restore($actor,'oj-problem',$problem,$index+1,$files)['ref'];
            $score = $problem['score'] ?? null;
            if ((!is_float($score) && !is_int($score)) || !is_finite((float)$score) || $score <= 0) {
                throw new DomainException('대회 문제별 점수가 올바르지 않습니다.');
            }
            $scores[$id] = $score;
        }
        // The judge requires both timestamps even for archived contests. Keep the duration and use a fresh draft window.
        $start = $this->clock->now()->modify('tomorrow');
        $end = $start->modify('+'.$data['duration'].' seconds');
        $p = $data['policy'];
        $command = new ContestSaveCommand(0,$data['title'],$data['description'],$start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),'private',null,$p['result_visibility'],$p['ranking_visibility'],$p['wrong_penalty_points'],
            $p['time_score_percent'],$p['partial_score_policy'],$p['scoring_policy'],$p['ranking_policy'],$p['freeze_minutes'],
            $p['blockly_profile_key'],$p['allow_ai_feedback'],$p['wrong_answer_policy'],$p['ip_policy'],array_keys($scores),
            $scores,[],$p['approval_required']);
        $id = $this->contests->save($actor,($this->login)($actor),$command);
        if (!\CodingPanda\OjPlatform\Shared\Assessment\ImportWrites::active()) {
            do_action('oj_assessment_share_on_rollback', fn() => $this->judge->remove($id));
        }
        $this->contests->setArchived($actor,$id,true);
        return ['ref'=>(string)$id,'url'=>'/oj-console/contests/'.$id.'/edit'];
    }
}
