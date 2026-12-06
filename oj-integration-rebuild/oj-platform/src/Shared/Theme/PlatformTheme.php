<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Shared\Theme;

use InvalidArgumentException;

/** One accent contract for the platform and every addon; verdict and chart colors stay semantic. */
final class PlatformTheme
{
    public static function presets(): array
    {
        static $presets;
        return $presets ??= json_decode((string)file_get_contents(dirname(__DIR__,3).'/resources/ui/theme-presets.json'),true,32,JSON_THROW_ON_ERROR);
    }

    public static function normalize(array $input): array
    {
        $preset=$input['preset']??'violet';$scheme=$input['scheme']??'auto';
        if (!is_string($preset)||!in_array($preset,[...array_keys(self::presets()),'custom'],true)
            || !in_array($scheme,['auto','light','dark'],true)) { throw new InvalidArgumentException('플랫폼 테마와 화면 모드를 선택하세요.'); }
        $accent=$preset==='custom'?($input['accent']??''):self::presets()[$preset][1];
        if (!is_string($accent)||preg_match('/^#[0-9a-f]{6}$/iD',$accent)!==1) { throw new InvalidArgumentException('강조색은 #으로 시작하는 여섯 자리 색상으로 입력하세요.'); }
        return ['preset'=>$preset,'accent'=>strtolower($accent),'scheme'=>$scheme];
    }

    public static function css(array $input): string
    {
        $theme=self::normalize($input);$light=self::declarations(self::colors($theme['accent'],false));$dark=self::declarations(self::colors($theme['accent'],true));
        $darkSelector='html:root[data-ojp-scheme="dark"]:not(:has([data-ojp-light-only]))';
        $autoSelector='html:root[data-ojp-scheme="auto"]:not(:has([data-ojp-light-only]))';
        return 'html:root,html:root body{'.$light.'}'.$darkSelector.','.$darkSelector.' body{'.$dark.'}'
            .'@media(prefers-color-scheme:dark){'.$autoSelector.','.$autoSelector.' body{'.$dark.'}}';
    }

    public static function colors(string $accent,bool $dark): array
    {
        if (preg_match('/^#[0-9a-f]{6}$/iD',$accent)!==1) { throw new InvalidArgumentException('유효한 강조색이 필요합니다.'); }
        $tokens=self::tokens($dark);$light=self::tokens(false);$base=$tokens['--ojp-color-surface'];
        $canonical=strtolower($accent)===strtolower($light['--ojp-color-primary']);
        $primary=$canonical?$tokens['--ojp-color-primary']:$accent;
        for($i=0;$i<40&&self::contrast($primary,$base)<4.5;$i++) { $primary=self::mix($primary,$dark?'#ffffff':'#000000',.08); }
        $preferredOn=$tokens['--ojp-color-on-accent'];
        $on=self::contrast($primary,$preferredOn)>=4.5?$preferredOn:(self::contrast($primary,'#ffffff')>=self::contrast($primary,'#000000')?'#ffffff':'#000000');
        $accentBackground=$canonical?$tokens['--ojp-color-accent-bg']:self::mix($base,$primary,$dark?.18:.08);
        $link=$primary;
        $linkSurfaces=array_map(static fn(string $name):string=>$tokens['--ojp-color-'.$name],['app','navigation','surface','elevated','subtle']);
        $linkSurfaces=array_merge($linkSurfaces,$dark?['#151719','#1c1c1e','#232325','#2c2c2e']:['#ffffff','#f5f5f7'],[$accentBackground]);
        for($i=0;$i<40&&min(array_map(static fn(string $surface):float=>self::contrast($link,$surface),$linkSurfaces))<4.5;$i++) { $link=self::mix($link,$dark?'#ffffff':'#000000',.08); }
        return ['--ojp-color-primary'=>$primary,'--ojp-color-primary-hover'=>self::mix($primary,$dark?'#ffffff':'#000000',.12),
            '--ojp-color-on-accent'=>$on,'--ojp-color-accent-bg'=>$accentBackground,'--ojp-color-link'=>$link,
            '--ojp-color-focus'=>$primary];
    }

    /** Shared colour roles are compiled into CSS and browser code from this same source. */
    private static function tokens(bool $dark): array
    {
        static $tokens;
        $tokens ??= json_decode((string)file_get_contents(dirname(__DIR__,3).'/resources/ui/design-tokens.json'),true,64,JSON_THROW_ON_ERROR);
        return $dark?array_replace($tokens['light'],$tokens['dark']):$tokens['light'];
    }

    public static function contrast(string $first,string $second): float
    {
        $luminance=static function(string $color):float{$sum=0;foreach([.2126,.7152,.0722] as $i=>$weight){$v=hexdec(substr($color,1+$i*2,2))/255;$sum+=$weight*($v<=.04045?$v/12.92:(($v+.055)/1.055)**2.4);}return $sum;};
        $a=$luminance($first);$b=$luminance($second);return (max($a,$b)+.05)/(min($a,$b)+.05);
    }
    private static function mix(string $first,string $second,float $ratio):string
    {
        $out='#';for($i=0;$i<3;$i++){$a=hexdec(substr($first,1+$i*2,2));$b=hexdec(substr($second,1+$i*2,2));$out.=sprintf('%02x',(int)round($a*(1-$ratio)+$b*$ratio));}return $out;
    }
    private static function declarations(array $colors): string { $out='';foreach($colors as $key=>$value){$out.=$key.':'.$value.';';}return $out; }
}
