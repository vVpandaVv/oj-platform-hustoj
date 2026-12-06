<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
use OjPhysicalComputing\Support\{Settings,ConsoleSettings,Diagnostics,OperationError};
use OjPhysicalComputing\Addon\SetupRest;
define('ABSPATH','/srv/wordpress/');
$testCapabilities=[\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_physical_computing_configure')=>true];$secret=str_repeat('private-key-',4);
$testOptions['oj_microbit_settings']=['runnerUrl'=>'http://127.0.0.1:3037','runnerToken'=>$secret,'retentionDays'=>5,'deleteOnUninstall'=>true,'other'=>'never import'];
Settings::adoptExistingRunnerConnection();$value=Settings::get();
verify($value['runnerUrl']==='http://127.0.0.1:3037'&&$value['runnerToken']===$secret,'Fresh plugin reuses only the installed runner connection');
verify($value['retentionDays']===365&&$value['deleteOnUninstall']===false&&!isset($value['other']),'No old retention, deletion or learning options migrate');
$snapshot=ConsoleSettings::snapshot();verify(!str_contains(json_encode($snapshot),$secret)&&$snapshot['tokenConfigured'],'Public settings snapshot never returns credentials');
verify(str_contains($snapshot['commands']['install'],'oj-physical-computing/runner/install.sh'),'Canonical plugin path appears in the selectable install command');
ConsoleSettings::save(['runnerToken'=>'','retentionDays'=>30]);verify(Settings::get()['runnerToken']===$secret&&Settings::get()['retentionDays']===30,'Empty credential preserves the installed secret');
$before=$testOptions;
foreach([['runnerToken'=>'short'],['runnerUrl'=>'http://foreign.test'],['retentionDays'=>-1],['unknown'=>'x']] as $invalid){throws(fn()=>ConsoleSettings::save($invalid),InvalidArgumentException::class,'Invalid settings rejected before persistence');verify($testOptions===$before,'Invalid request has no writes');}
$testCapabilities=['manage_options'=>true,\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_physical_computing_teach')=>true];throws(fn()=>ConsoleSettings::snapshot(),OperationError::class,'Teachers and learners cannot read configuration');
$denied=SetupRest::call('save',new WP_REST_Request([],[],'not-json'));verify($denied instanceof WP_Error&&$denied->data['status']===403,'Administrator guard precedes parsing untrusted input');
verify(!SetupRest::permission(),'Settings routes require the operator capability');
$testCapabilities=[\CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1::wordpress('oj_physical_computing_configure')=>true];Settings::adoptExistingRunnerConnection();verify(Settings::get()['retentionDays']===30,'Repeated activation does not overwrite new configuration');
verify(Diagnostics::cpu(['cpu 10 2 8 100 5 1 2 3 99 22'])===['idle'=>105.0,'total'=>131.0],'Server CPU counts iowait as idle and excludes duplicated guest counters');
verify(Diagnostics::cpu(['cpu broken'])===null,'Unavailable host metrics remain unknown');
echo '[console-settings] '.$testChecks." checks passed (authority, fresh setup, secrets, validation, host metrics)\n";
