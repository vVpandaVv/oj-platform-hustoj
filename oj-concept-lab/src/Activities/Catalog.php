<?php
declare(strict_types=1);
namespace OjConceptLab\Activities;
final class Catalog {
    public const PATH='/oj-addons/oj-concept-lab/activities';
    public const ITEMS = [
        'outlier-detection'=>['이상치 탐색과 대표값 비교','데이터 분석','관측값을 검토·제외하며 분포와 평균·중앙값의 변화를 비교합니다.','chart-scatter'],
        'missing-values'=>['결측값 처리 방법 비교','데이터 분석','자료의 특성에 따라 대체·보간·보류의 결과를 비교합니다.','activity'],
        'data-visualization'=>['데이터 시각화와 그래프 표현','데이터 분석','범주·시계열·분포·관계를 알맞은 그래프로 표현합니다.','chart-no-axes-column'],
        'data-extraction'=>['조건에 따른 데이터 필터링과 추출','데이터 분석','행 조건과 필요한 열을 바꾸며 실제 출력 자료를 확인합니다.','filter'],
        'data-structure-lab'=>['스택·큐·우선순위 큐','알고리즘','삽입과 삭제를 직접 실행하며 저장·출력 순서를 비교합니다.','list'],
        'ai-classifier-lab'=>['특성과 규칙에 따른 분류 경계','인공지능 기초','입력 특성·임계값·비교 방향이 분류 결과에 미치는 영향을 봅니다.','sliders-horizontal'],
        'binary-search'=>['정렬된 자료의 이진 탐색','알고리즘','중간 인덱스의 값과 목표를 비교하며 후보를 절반씩 줄이는 과정을 추적합니다.','search'],
        'privacy'=>['공개 범위와 개인정보 최소 공개','정보윤리','공개 목적에 필요한 정보는 남기고 비공개 정보는 가립니다.','eye-off'],
        'network-routing'=>['네트워크 경로와 전송 비용','컴퓨팅 시스템','연결별 비용과 출발·도착 지점을 바꾸며 경로별 비용 합을 비교합니다.','network'],
        'run-length-encoding'=>['연속 길이 부호화와 무손실 압축','데이터 표현','연속된 같은 문자를 묶고 원문 복원과 저장 크기를 비교합니다.','package'],
        'multicore-scheduling'=>['멀티코어의 병렬 처리와 작업 배치','컴퓨팅 시스템','코어 수와 작업 배치를 바꾸며 직렬·병렬 완료 시간과 유휴 시간을 비교합니다.','cpu'],
    ];
    private const HUB = [
        'outlier-detection'=>['이상치·대표값','평균·중앙값 비교','chart-scatter','blue'],
        'missing-values'=>['결측값 처리','빈 값을 채우는 방법','square-dashed','coral'],
        'data-visualization'=>['데이터 시각화','자료를 그래프로','chart-no-axes-combined','mint'],
        'data-extraction'=>['데이터 필터링·추출','조건에 맞는 행과 열','list-filter','amber'],
        'data-structure-lab'=>['스택·큐·우선순위 큐','넣기·꺼내기 순서','layers','mint'],
        'ai-classifier-lab'=>['분류 경계','규칙에 따른 분류','split','coral'],
        'binary-search'=>['이진 탐색','후보를 반씩 줄이기','search','amber'],
        'privacy'=>['개인정보 최소 공개','꼭 필요한 정보만','shield-check','mint'],
        'network-routing'=>['네트워크 경로','경로별 비용 비교','network','blue'],
        'run-length-encoding'=>['연속 길이 부호화','같은 문자 묶기','file-archive','coral'],
        'multicore-scheduling'=>['멀티코어 병렬 처리','코어 수와 완료 시간','cpu','amber'],
    ];
    public const SCHOOL_KEY='activity_visibility';
    private static array $cache=[];

    /**
     * Activities for the current person. $closed overrides the closed list
     * (the manage screen passes the value being edited).
     */
    public static function all(bool $include_closed=false,?array $closed=null): array {
        $closed??=self::closed_ids(); $items=[];
        foreach(self::ITEMS as $id=>[$title,$category,$description,$icon]) {
            if(!$include_closed&&in_array($id,$closed,true)) continue;
            [$hubTitle,$hubDescription,$hubIcon,$tone]=self::HUB[$id];
            $items[$id]=compact('id','title','category','description','icon','hubTitle','hubDescription','hubIcon','tone')+['open'=>!in_array($id,$closed,true),'url'=>home_url(self::PATH.'/'.$id)];
        }
        return $items;
    }
    /** Site option: the only rule on older platforms and the built-in school value. */
    public static function site_closed(): array {
        return array_values(array_filter((array)get_option('oj_concept_lab_closed',[]),'is_string'));
    }

    /**
     * D-013: "활동 공개" is a school default with teacher versions (key
     * activity_visibility, value id => open). A person sees the union over
     * their schools of their value there (own version while used, otherwise the
     * school default): an activity is open when any applicable value opens
     * it. A learner also gets the values of their teachers in that school
     * (AddonLearnerTeachersV1: group owners/managers, class instructors);
     * without that extra, their school default. Guests: default school.
     */
    public static function closed_ids(?int $user=null,bool $fresh=false): array {
        $schools=\OjConceptLab\Addon\Schools::gateway();
        if($schools===null) return self::site_closed();
        $user??=function_exists('get_current_user_id')?(int)get_current_user_id():0;
        if(!$fresh && isset(self::$cache[$user])) return self::$cache[$user];
        try {
            $closed=null;
            // Teachers of a learner (API 1.14 optional extra): their versions reach their students.
            $teachers=$user>0&&$schools instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonLearnerTeachersV1?$schools->learnerTeacherIds($user):[];
            foreach($user>0?$schools->schoolKeysOf($user):[0] as $school){
                $values=[$user>0?$schools->teacherDefault(self::SCHOOL_KEY,$user,(int)$school,self::built_in())->effectiveValue()
                    :$schools->schoolDefault(self::SCHOOL_KEY,(int)$school,self::built_in())->value()];
                foreach($teachers as $teacher) if((int)$teacher!==$user&&$schools->belongsTo((int)$teacher,(int)$school))
                    $values[]=$schools->teacherDefault(self::SCHOOL_KEY,(int)$teacher,(int)$school,self::built_in())->effectiveValue();
                foreach($values as $value){$here=self::closed_from_value($value);$closed=$closed===null?$here:array_values(array_intersect($closed,$here));}
            }
            $closed??=self::site_closed();
        } catch(\Throwable $e) { if ($fresh) throw $e; $closed=self::site_closed(); }
        return self::$cache[$user]=$closed;
    }
    /** @return array<string,bool> */
    public static function built_in(): array { return array_fill_keys(self::site_closed(),false); }
    public static function closed_from_value(mixed $value): array {
        if(!is_array($value)) return self::site_closed();
        $closed=array_values(array_filter(self::site_closed(),static fn(string $id):bool=>!array_key_exists($id,$value)));
        foreach($value as $id=>$open) if(is_string($id)&&isset(self::ITEMS[$id])&&!$open) $closed[]=$id;
        return array_values(array_unique($closed));
    }
    public static function flush(): void { self::$cache=[]; }

    /** The school the manage screen edits: the requested one when the person belongs to it, else their home school. */
    public static function editor_school(int $user,mixed $requested=null): ?int {
        $schools=\OjConceptLab\Addon\Schools::gateway();
        if($schools===null||$user<1) return null;
        try {
            if(is_numeric($requested)&&(int)$requested>=0&&$schools->belongsTo($user,(int)$requested)) return (int)$requested;
            return $schools->homeSchoolKey($user);
        } catch(\Throwable $e) { return null; }
    }
    /** School admins edit the school default; other managers save their own version. */
    public static function edits_school_default(int $user,int $school): bool {
        $schools=\OjConceptLab\Addon\Schools::gateway();
        try { return $schools!==null&&$schools->isSchoolAdmin($user,$school); } catch(\Throwable $e) { return false; }
    }
    public static function editor_closed(int $user,?int $school): array {
        $schools=\OjConceptLab\Addon\Schools::gateway();
        if($schools===null||$school===null) return self::site_closed();
        try {
            return self::closed_from_value(self::edits_school_default($user,$school)
                ?$schools->schoolDefault(self::SCHOOL_KEY,$school,self::built_in())->value()
                :$schools->teacherDefault(self::SCHOOL_KEY,$user,$school,self::built_in())->effectiveValue());
        } catch(\Throwable $e) { return self::site_closed(); }
    }
    /** Saves a school value; returns 'school' or 'teacher'. Platform refusals propagate. */
    public static function save_school_closed(int $user,int $school,array $closed): string {
        $schools=\OjConceptLab\Addon\Schools::gateway();
        if($schools===null) throw new \LogicException('school API unavailable');
        $map=[];foreach(array_keys(self::ITEMS) as $id) $map[$id]=!in_array($id,$closed,true);
        if(self::edits_school_default($user,$school)){$schools->saveSchoolDefault($user,self::SCHOOL_KEY,'개념 체험 공개',$school,$map);$target='school';}
        else{$schools->saveTeacherDefault($user,self::SCHOOL_KEY,$school,$map);$target='teacher';}
        self::$cache=[];
        return $target;
    }

    public static function data(string $id): array {
        static $banks;
        $banks??=json_decode((string)file_get_contents(OJ_CONCEPT_LAB_PATH.'resources/data/examples.json'),true,512,JSON_THROW_ON_ERROR);
        return $banks[$id]??[];
    }
}
