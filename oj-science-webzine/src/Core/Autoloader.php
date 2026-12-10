<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine\Core;

final class Autoloader
{
    private static bool $registered=false;
    public static function register():void
    {
        if(self::$registered)return;
        self::$registered=true;
        spl_autoload_register(static function(string $class):void{
            $prefix='CodingPanda\\ScienceWebzine\\';
            if(!str_starts_with($class,$prefix))return;
            $name=substr($class,strlen($prefix));
            if(!preg_match('/^[A-Z][A-Za-z]+(?:\\\\[A-Z][A-Za-z]+)*$/D',$name))return;
            $file=dirname(__DIR__).'/'.str_replace('\\','/',$name).'.php';
            if(is_file($file))require_once $file;
        });
    }
}
