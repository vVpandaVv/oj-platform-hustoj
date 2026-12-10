<?php
declare(strict_types=1);
require dirname(__DIR__).'/module.php';
use CodingPanda\ScienceWebzine\{Issues, Registration};
use CodingPanda\OjPlatform\AddonApi\V1\{AddonRegistrationGatewayV1, AddonPageRequestV1, AddonAiTaskRequestV1};
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifestBuilder;
$platform=$argv[1]??'';
if(!is_dir($platform.'/src/AddonApi/V1'))throw new RuntimeException('Pass the local OJ core root.');
spl_autoload_register(static function(string $class)use($platform):void{
    $prefix="CodingPanda\\OjPlatform\\";
    if(str_starts_with($class,$prefix)){
        $path=$platform.'/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        if(is_file($path)) require $path;
    }
});
$db=new PDO('sqlite::memory:');
$store=new Issues($db);$store->migrate();
$gateway=new class implements AddonRegistrationGatewayV1{
    public ?AddonManifestBuilder $builder=null;
    public function apiVersion():string{return '1.17.0';}
    public function register(string $addonId,callable $build):void{
        if($addonId!=='oj-science-webzine')throw new RuntimeException('wrong slug');
        $this->builder=new AddonManifestBuilder();
        $build($this->builder);
    }
};
(new Registration($store))->register($gateway);
$manifest=$gateway->builder->close();
$package=require dirname(__DIR__).'/plugin-package.php';
if($manifest->version()!=='1.0.0-rc.11'||$manifest->version()!==$package['version']
    ||$manifest->requiresPlatform()!=='>=2.22.1 <3.0.0'||$manifest->requiresAddonApi()!=='^1.17'
    ||$package['requires']!==['oj-platform:^2.22.1'])throw new RuntimeException('release dependency metadata differs');
$routes=array_column(array_map(static fn($page)=>['path'=>$page->path(),'key'=>$page->key()],$manifest->publicPages()),'path','key');
if(count($routes)!==3||!in_array('/oj-addons/oj-science-webzine/issues/{issue_key}/articles/{article_slug}',$routes,true))throw new RuntimeException('missing article route');
foreach($manifest->publicPages() as $page){
    $r=$page->handler()->handle(new AddonPageRequestV1($page->key(),1,[],[],'ko_KR','test.1'));
    if($r->status()!==503)throw new RuntimeException('expected fail-closed runtime');
}
try{
    new AddonAiTaskRequestV1('addon.oj_science_webzine.editorial_draft','v1',0,'test.2',['source'=>'fixture']);
}catch(InvalidArgumentException){
    echo "PASS: real OJ 1.17 manifest builder, 3 routes, inactive runtime 503; actor-zero AI request rejected\n";
    exit(0);
}
throw new RuntimeException('Expected OJ 1.17 to reject unsigned system actor zero.');
