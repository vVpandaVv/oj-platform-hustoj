<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

final class Cli
{
    public static function register():void
    {
        if(!defined('WP_CLI')||!WP_CLI||!class_exists('WP_CLI'))return;
        foreach(['import-legacy','import-job'] as $command){
            \WP_CLI::add_command('oj-webzine '.$command,static function(array $args)use($command):void{
                try{
                    if(!Settings::allowed((int)\get_current_user_id()))throw new \DomainException('denied');
                    if(count($args)!==($command==='import-job'?2:1))throw new \DomainException('invalid_arguments');
                    $result=$command==='import-job'?WordPressStorage::importJob($args[0],$args[1]):LegacyImport::run($args[0]);
                    \WP_CLI::line(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                }catch(\Throwable $error){
                    \WP_CLI::error($error instanceof \DomainException?$error->getMessage():'webzine_import_failed');
                }
            });
        }
    }
}
