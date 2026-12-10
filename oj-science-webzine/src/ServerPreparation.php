<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DomainException;

/** Display-only SSH instructions. Web requests never execute the privileged installer. */
final class ServerPreparation
{
    private static function escape(string $text):string{return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function quote(string $text):string{return "'".str_replace("'","'\"'\"'",$text)."'";}
    public static function command(string $mode='--apply',?string $root=null,?string $script=null,?string $version=null):string
    {
        $root??=defined('ABSPATH')?(string)ABSPATH:'';
        $script??=dirname(__DIR__).'/resources/server/install.sh';
        $version??=PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        if(!in_array($mode,['--check','--apply'],true)||!preg_match('/^8\.([0-9]{1,2})$/D',$version,$match)||(int)$match[1]<3
            ||$root===''||$script===''||preg_match('/[\x00-\x1F\x7F]/',$root.$script))throw new DomainException('invalid_server_command');
        return 'sudo bash '.self::quote($script).' webzine '.self::quote(rtrim($root,'/\\')?:'/').' '.self::quote($version).' '.$mode;
    }
    public static function activationHint():string
    {
        if(!defined('ABSPATH'))return ' 플러그인의 resources/server/README.md에서 일괄 설치 방법을 확인하세요.';
        try{return " Ubuntu/Debian·PHP-FPM 서버라면 SSH에서 다음 명령을 실행한 뒤 다시 활성화해 주세요.\n".self::command();}
        catch(DomainException){return ' 플러그인의 resources/server/README.md에서 지원 환경과 설치 방법을 확인하세요.';}
    }
    public static function panel():string
    {
        $html='<section class="ojwz-dialog" id="ojwz-server-preparation" aria-labelledby="ojwz-server-title" data-ojwz-dialog>'
            .'<div class="ojwz-dialog-heading"><h2 id="ojwz-server-title">웹진 서버 준비</h2><button type="button" class="ojwz-button-secondary" data-ojwz-close>닫기</button></div>'
            .'<p>WordPress와 같은 Ubuntu/Debian·PHP-FPM 서버의 SSH에서 실행해요. 현재 웹 PHP '.self::escape(PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION).'에 맞춘 명령이에요.</p>'
            .'<p>지원 환경을 먼저 확인한 뒤 일괄 설치를 진행해요. 패키지 설치와 PHP-FPM 재시작은 수업·제출이 없는 유지보수 시간에 실행해 주세요.</p>';
        try{
            foreach(['--check'=>['사전 확인 (변경 없음)','check'],'--apply'=>['확장 일괄 설치·활성화','apply']] as $mode=>[$label,$id]){
                $field='server-command-ojwz-'.$id;
                $html.='<label for="'.$field.'">'.$label.'</label><textarea class="ojwz-server-command" id="'.$field.'" readonly rows="4" spellcheck="false">'.self::escape(self::command($mode)).'</textarea>'
                    .'<div class="ojwz-toolbar"><button type="button" class="ojwz-button-secondary" data-ojp-copy-target="'.$field.'">명령 복사</button></div>';
            }
        }catch(DomainException){$html.='<p role="status">이 PHP 버전에서는 일괄 설치 명령을 만들 수 없어요. resources/server/README.md에서 지원 환경을 확인해 주세요.</p>';}
        return $html.'<p>일괄 설치는 같은 버전의 PHP CLI·mbstring·XML 패키지를 준비하고 CLI와 FPM에서 확장을 켠 뒤 FPM 설정 검사·재시작·상태 확인을 진행해요. 이후 플러그인을 활성화하고 웹진 설정을 저장해 주세요.</p>'
            .'<p>기존 WordPress DB를 사용해요. 이전 SQLite 자료가 있다면 설치 안내서의 이관 절차를 먼저 완료해 주세요. 상세 안내는 플러그인 안 resources/server/README.md에 있어요.</p>'
            .'<p>복사가 되지 않으면 명령 입력란을 선택해 직접 복사할 수 있어요.</p></section>';
    }
}
