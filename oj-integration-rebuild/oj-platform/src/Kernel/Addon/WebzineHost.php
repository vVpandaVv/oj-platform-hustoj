<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
use CodingPanda\OjPlatform\Shared\Ai\DestinationGuardedAiTaskRouter;
use CodingPanda\ScienceWebzine\{EditorialPulse, EditorialUi, Issue, Issues, Registration, Suggestions, Workflow};
use DomainException;
use PDO;

/** Webzine runtime used by the WordPress upload plugin or the legacy development bundle. */
final class WebzineHost
{
    private readonly ?string $storage;
    /** Version 2 upload sources provide persistence; version 1 retains private SQLite files. */
    private readonly ?array $runtime;
    private readonly string $module;
    private ?Registration $registration=null;

    public function __construct(string $platformDir, private readonly DestinationGuardedAiTaskRouter $ai, private readonly ?\Closure $routePath=null,
        private readonly ?\Closure $actor=null, private readonly ?\Closure $permissions=null,
        private readonly ?array $source=null,
        private readonly WordPressWebzineAdapter $wordpress=new WordPressWebzineAdapter())
    {
        $runtime=$source['runtime']??null;
        if($source!==null&&array_key_exists('runtime',$source)){
            if(!is_array($runtime))throw new DomainException('webzine_upload_invalid');
            foreach(['database','locked','job','receipt','start_receipt','finish_receipt'] as $callback){
                if(!is_callable($runtime[$callback]??null))throw new DomainException('webzine_upload_invalid');
            }
        }
        $base=null;
        if($runtime===null){
            $config=$source!==null?($source['storage']??null):$this->setting('OJ_WEBZINE_STORAGE');
            $base=is_string($config)&&$config!==''?realpath($config):false;
            if($base===false||!is_dir($base))throw new DomainException('webzine_storage_missing');
            foreach([$platformDir,...$this->wordpress->webRoots()] as $root){
                $resolved=$root!==''?realpath($root):false;
                if($resolved!==false&&self::within($base,$resolved))throw new DomainException('webzine_storage_in_web_root');
            }
        }
        $bundle=rtrim((string)realpath($platformDir), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'bundled'.DIRECTORY_SEPARATOR.'oj-science-webzine';
        if($source!==null){
            if(!is_callable($source['setting']??null))throw new DomainException('webzine_upload_invalid');
            $pluginDirectory=$this->wordpress->pluginDirectory();
            $module=$source['module']??null;
            if($pluginDirectory===false||!is_string($module))throw new DomainException('webzine_upload_invalid');
            $bundle=$pluginDirectory.DIRECTORY_SEPARATOR.'oj-science-webzine';
            if(realpath($module)!==$bundle.DIRECTORY_SEPARATOR.'module.php')throw new DomainException('webzine_upload_invalid');
        }
        $file=$bundle.DIRECTORY_SEPARATOR.'module.php';
        if(!is_file($file)||is_link($file)||is_link($bundle)||realpath($bundle)!==$bundle)throw new DomainException('webzine_bundle_missing');
        $this->storage=$base;$this->runtime=$runtime;$this->module=$file;
    }

    private static function within(string $path,string $root):bool
    {
        $normalize=static fn(string $s):string=>rtrim(str_replace('\\','/',DIRECTORY_SEPARATOR==='\\'?strtolower($s):$s),'/');
        $p=$normalize($path);$r=$normalize($root);
        return $p===$r||str_starts_with($p,$r.'/');
    }

    private function setting(string $key):mixed
    {
        if(defined($key))return constant($key);
        if($this->source!==null)return ($this->source['setting'])($key);
        return getenv($key);
    }

    public function register(AddonRegistrationGatewayV1 $gateway):void
    {
        require_once $this->module;
        $this->wordpress->registerCli(
            function():void { $this->issues(true)->migrate(); $this->workflow()->migrate(); },
            fn(string $key):array=>$this->runDraft($key,time()),
            fn():array=>$this->runPulse(time()),
            fn():array=>$this->runMonthly(time())
        );
        if($this->runtime===null&&!is_file($this->storage.DIRECTORY_SEPARATOR.'issues.sqlite'))return;
        $ui=null;
        if($this->routePath!==null&&$this->actor!==null&&$this->permissions!==null&&$this->wordpress->supportsEditorialActions()){
            $writer=null;
            if((string)$this->setting('OJ_WEBZINE_REWRITE')==='1'){
                $writer=function(int $school,string $key,array $job,string $feedback):array{
                    [$profile,$provider]=$this->aiConfiguration();
                    return (new WebzineWorker($this->ai,$this->issues(),$profile,$provider))
                        ->rewriteArticle($school,$key,$job,$feedback,time());
                };
            }
            $ui=new EditorialUi($this->workflow(),$this->permissions,$this->routePath,$this->withLock(...),$writer,$this->setting(...));
        }
        $this->registration=new Registration($this->issues(),$this->routePath,$ui);
        $this->registration->register($gateway);
        if($ui!==null){
            $this->wordpress->registerEditorialAction($ui,$this->actor,fn(int $actor):int=>$this->registration->school($actor));
        }
    }

    private function file(string $name,bool $canCreate=false):string
    {
        if($this->storage===null)throw new DomainException('webzine_private_file_unavailable');
        $path=$this->storage.DIRECTORY_SEPARATOR.$name;
        if(is_link($path)||(!is_file($path)&&(!$canCreate||file_exists($path))))throw new DomainException('webzine_private_file_unavailable');
        return $path;
    }

    private function issues(bool $create=false): Issues
    {
        return new Issues($this->database($create));
    }

    private function database(bool $create=false):object
    {
        if($this->runtime!==null)return ($this->runtime['database'])();
        $path=$this->file('issues.sqlite',$create);
        $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=3000');
        return $db;
    }

    public function runPulse(int $now):array
    {
        if((string)$this->setting('OJ_WEBZINE_PULSE')!=='1')throw new DomainException('editorial_pulse_disabled');
        [$scope,$profile,$provider]=$this->configuration();
        return $this->withLock(function()use($scope,$profile,$provider,$now):array{
            $worker=new WebzineWorker($this->ai,$this->issues(),$profile,$provider);
            return (new EditorialPulse($this->database()))->tick($scope,$now,$this->wordpress->downloadFeed(...),
                static fn(string $issue,array $job,int $at):array=>$worker->preview($scope,$issue,$job,$at))?:['pulse'=>'no_due_slot'];
        });
    }

    private function workflow():Workflow
    {
        $db=$this->database();return new Workflow($db,new Issues($db),new Suggestions($db));
    }

    private function withLock(callable $action):mixed
    {
        if($this->runtime!==null)return ($this->runtime['locked'])($action);
        $lock=fopen($this->file('editorial.lock',true),'c+b');
        if($lock===false)throw new DomainException('editorial_lock_unavailable');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))throw new DomainException('editorial_job_busy');
            return $action();
        }finally{fclose($lock);}
    }

    public function runMonthly(int $now):array
    {
        if((string)$this->setting('OJ_WEBZINE_MONTHLY')!=='1')throw new DomainException('editorial_monthly_disabled');
        $scope=$this->cliSchool();
        return $this->withLock(function()use($scope,$now):array{
            return $this->workflow()->monthTick($scope,$now,function(string $key,array $job,int $at)use($scope):array{
                [, $profile,$provider]=$this->configuration();
                return (new WebzineWorker($this->ai,$this->issues(),$profile,$provider))->studentPreview($scope,$key,$job,$at);
            });
        });
    }

    private function cliSchool():int
    {
        $cron=$this->source!==null && (string)$this->setting('OJ_WEBZINE_SCHEDULE')==='1'
            &&$this->wordpress->isDoingCron();
        if((PHP_SAPI!=='cli'&&!$cron)||$this->registration===null||!$this->registration->ready())throw new DomainException('editorial_job_not_ready');
        $scope=(string)$this->setting('OJ_WEBZINE_SCHOOL');
        if(!is_string($scope)||!preg_match('/^(?:0|[1-9][0-9]{0,8})$/D',$scope))throw new DomainException('editorial_configuration_missing');
        return (int)$scope;
    }

    private function configuration():array
    {
        $scope=$this->cliSchool();
        [$profile,$provider]=$this->aiConfiguration();
        return [$scope,$profile,$provider];
    }

    private function aiConfiguration():array
    {
        $profile=(string)$this->setting('OJ_WEBZINE_AI_PROFILE');
        $provider=(string)$this->setting('OJ_WEBZINE_AI_PROVIDER');
        if(!is_string($profile)||!preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/D',$profile)
            ||!in_array($provider,['ollama','mlx_lm','vllm','sglang','openai_compatible_gateway'],true))throw new DomainException('editorial_configuration_missing');
        return [$profile,$provider];
    }

    public function runDraft(string $key,int $now):array
    {
        if(PHP_SAPI!=='cli')throw new DomainException('editorial_job_not_ready');
        [$scope,$profile,$provider]=$this->configuration();
        Issue::month($key);
        return $this->withLock(function()use($key,$scope,$profile,$provider,$now):array{
            [$job,$digest]=$this->draftJob($key);
            $receipt=hash('sha256',json_encode([(string)$scope,$key,$profile,$provider,$digest],JSON_THROW_ON_ERROR));
            $previous=$this->receipt($receipt);
            if($previous!==null){
                if(is_int($previous['revision']??null))return $previous;
                throw new DomainException('editorial_outcome_uncertain');
            }
            // Write before any paid call; uncertain failures require operator reconciliation.
            $this->startReceipt($receipt);
            $result=(new WebzineWorker($this->ai,$this->issues(),$profile,$provider))->draft((int)$scope,$key,$job,$now);
            $receiptData=['revision'=>$result['revision'],'hash'=>$result['hash']];
            $this->finishReceipt($receipt,$receiptData);
            return $receiptData;
        });
    }

    private function draftJob(string $key):array
    {
        if($this->runtime!==null){
            $job=($this->runtime['job'])($key);
            if(!is_array($job)||!is_array($job['payload']??null)||!is_string($job['digest']??null)
                ||!preg_match('/^[a-f0-9]{64}$/D',$job['digest']))throw new DomainException('editorial_job_input_invalid');
            return [$job['payload'],$job['digest']];
        }
        $raw=file_get_contents($this->file('job-'.$key.'.json'),false,null,0,32769);
        if(!is_string($raw)||strlen($raw)>32768)throw new DomainException('editorial_job_input_unavailable');
        $job=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($job))throw new DomainException('editorial_job_input_invalid');
        return [$job,hash('sha256',$raw)];
    }

    private function receipt(string $key):?array
    {
        if($this->runtime!==null){
            $previous=($this->runtime['receipt'])($key);
        }else{
            $path=$this->file('receipt-'.$key.'.json',true);
            if(!is_file($path))return null;
            $previous=json_decode((string)file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
            if(!is_array($previous))throw new DomainException('editorial_outcome_uncertain');
        }
        if($previous!==null&&!is_array($previous))throw new DomainException('editorial_outcome_uncertain');
        return $previous;
    }

    private function startReceipt(string $key):void
    {
        if($this->runtime!==null){($this->runtime['start_receipt'])($key);return;}
        $path=$this->file('receipt-'.$key.'.json',true);
        if(file_put_contents($path,'{"status":"started"}',LOCK_EX)===false)throw new DomainException('editorial_receipt_unavailable');
    }

    private function finishReceipt(string $key,array $receipt):void
    {
        if($this->runtime!==null){($this->runtime['finish_receipt'])($key,$receipt);return;}
        $path=$this->file('receipt-'.$key.'.json',true);
        $part=$this->file('receipt-'.$key.'.tmp',true);
        if(file_put_contents($part,json_encode($receipt,JSON_THROW_ON_ERROR),LOCK_EX)===false||!rename($part,$path))throw new DomainException('editorial_receipt_unavailable');
    }
}
