<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DomainException;

final class Installer
{
    public const OPTION='oj_science_webzine_setup_v1';
    public const SCHEMA_OPTION='oj_science_webzine_db_version';
    public const BACKEND_OPTION='oj_science_webzine_backend';
    public const MIGRATION_OPTION='oj_science_webzine_migration_pending';
    public const IMPORT_OPTION='oj_science_webzine_import_sha256';
    private static ?Database $database=null;
    public static function config(string $key):mixed
    {
        if(defined($key))return constant($key);
        $value=getenv($key);if($value!==false)return $value;
        $opts=\get_option(self::OPTION,[]);
        return is_array($opts)?($opts[$key]??null):null;
    }
    public static function supported():bool
    {
        return defined('OJ_PLATFORM_WEBZINE_UPLOAD_BRIDGE')&&(int)constant('OJ_PLATFORM_WEBZINE_UPLOAD_BRIDGE')>=2
            &&defined('OJ_PLATFORM_VERSION')&&version_compare((string)constant('OJ_PLATFORM_VERSION'),'2.22.1','>=')
            &&version_compare((string)constant('OJ_PLATFORM_VERSION'),'3.0.0','<')
            &&defined('OJ_PLATFORM_ADDON_API_VERSION')&&version_compare((string)constant('OJ_PLATFORM_ADDON_API_VERSION'),'1.17.0','>=')
            &&version_compare((string)constant('OJ_PLATFORM_ADDON_API_VERSION'),'2.0.0','<');
    }
    public static function missingExtensions():array
    {
        $missing=[];
        if(!function_exists('mb_check_encoding'))$missing[]='mbstring';
        if(!function_exists('simplexml_load_string'))$missing[]='SimpleXML';
        return $missing;
    }
    public static function migrationPending():bool
    {
        if(!function_exists('get_option'))return false;
        if(\get_option(self::MIGRATION_OPTION,false))return true;
        $legacy=self::config('OJ_WEBZINE_STORAGE');
        return \get_option(self::BACKEND_OPTION)!=='wordpress'&&is_string($legacy)&&$legacy!=='';
    }
    public static function database():Database
    {
        if(self::$database===null){
            global $wpdb;
            if(!is_object($wpdb)||!is_string($wpdb->prefix??null))throw new DomainException('database_unavailable');
            self::$database=new Database($wpdb,$wpdb->prefix);
            try{
                if(\get_option(self::SCHEMA_OPTION)!==Schema::VERSION
                    ||(\get_option(self::BACKEND_OPTION)!=='wordpress'&&!\get_option(self::MIGRATION_OPTION,false)))self::install();
                else self::$database->markSchemaReady();
            }catch(\Throwable $error){self::$database=null;throw $error;}
        }
        return self::$database;
    }
    public static function install():void
    {
        if(!self::supported())throw new DomainException('bridge_required');
        if(self::missingExtensions()!==[])throw new DomainException('missing_php_extensions');
        global $wpdb;
        if(!is_object($wpdb)||!is_string($wpdb->prefix??null))throw new DomainException('database_unavailable');
        self::$database??=new Database($wpdb,$wpdb->prefix);
        self::$database->migration(static fn()=>self::$database->installSchema());
        \update_option(self::SCHEMA_OPTION,Schema::VERSION,false);
        if(\get_option(self::SCHEMA_OPTION)!==Schema::VERSION)throw new DomainException('database_marker_failed');
        if(\get_option(self::BACKEND_OPTION)!=='wordpress'){
            $storage=self::config('OJ_WEBZINE_STORAGE');
            // A missing mount or unreadable legacy path must never appear to be a new site.
            if(is_string($storage)&&$storage!==''){
                \update_option(self::MIGRATION_OPTION,true,false);
                if(!\get_option(self::MIGRATION_OPTION,false))throw new DomainException('database_marker_failed');
            }else{
                \update_option(self::BACKEND_OPTION,'wordpress',false);
                if(\get_option(self::BACKEND_OPTION)!=='wordpress')throw new DomainException('database_marker_failed');
                \delete_option(self::MIGRATION_OPTION);
            }
        }
    }
    public static function source():array
    {
        return ['module'=>dirname(__DIR__).DIRECTORY_SEPARATOR.'module.php',
            'setting'=>self::config(...),'runtime'=>WordPressStorage::callbacks()];
    }
}
