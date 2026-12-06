<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Ui\View;

final class NativeParticipationView
{
    private static function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function config(array $v):string{return self::e(json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));}
    public static function teacher(array $scope,array $monitorScopes=[],bool $apply=false):string
    {
        $html='<section class="ojp-section"><h2>평가 참여 설정</h2><p>새 참여에 사용할 규칙을 저장하세요. 이미 시작한 응시는 자동 전환하지 않습니다.</p><div data-ojp-participation-settings="'.self::config(['scope'=>$scope]).'"></div>';
        if($apply){$html.='<div data-ojp-participation-native="'.self::config(['scope'=>$scope,'operation'=>'apply']).'"><p>이 대회의 현재 문제 판에 규칙을 고정합니다. 진행 중인 기존 참가자는 그대로 유지합니다.</p><button class="ojp-button" type="button" data-native-participation-submit>현재 평가에 참여 규칙 적용</button><p role="status" data-native-participation-status></p></div>';}
        if($monitorScopes){$html.='<h3>참여 현황</h3><div data-ojp-participation-monitor="'.self::config(['scopes'=>$monitorScopes]).'"></div>';}
        return $html.'</section>';
    }
    public static function student(array $scope,?array $run):string
    {
        $finished=($run['status']??null)==='finished';$active=$run!==null&&!$finished;
        return '<section class="ojp-section" data-ojp-participation-native="'.self::config(['scope'=>$scope,'operation'=>$active?'finish':'start']).'"><h2>평가 참여</h2><p>'.($finished?'평가 참여를 마쳤습니다. 접수된 제출과 결과는 그대로 보존됩니다.':($active?'평가 참여 중입니다. 풀이 제출 한 번으로 전체 평가가 종료되지는 않습니다.':'참여 규칙을 확인한 뒤 평가 시작을 누르세요. 아직 응시는 시작되지 않았습니다.')).'</p>'
            .($finished?'':'<button class="ojp-button '.($active?'':'ojp-button--primary').'" type="button" data-native-participation-submit>'.($active?'평가 마치기':'평가 시작').'</button>')
            .'<p role="status" data-native-participation-status></p></section>';
    }
}
