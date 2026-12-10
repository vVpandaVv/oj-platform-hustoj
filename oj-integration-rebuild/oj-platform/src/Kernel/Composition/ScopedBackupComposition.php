<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Composition;

use CodingPanda\OjPlatform\Kernel\Addon\{AcceptedAddonCatalog,AddonCapabilityKeys};
use CodingPanda\OjPlatform\Modules\Migration\Application\BackupScopePolicy;
use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\WordPressScopedBackups;
use CodingPanda\OjPlatform\Modules\Migration\Presentation\Console\ScopedBackupPage;
use CodingPanda\OjPlatform\Modules\Migration\Presentation\Action\{ScopedBackupAction,ScopedBackupRestoreAction};
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SettingsManager,FeatureFlags};

final class ScopedBackupComposition
{
    public function assemble(AccountShellBundle $accounts,Authorization $permissions,SettingsManager $settings,
        FeatureFlags $features,AcceptedAddonCatalog $catalog,\Closure $addons,\Closure $contexts,?\Closure $judgeFactory=null,string|\Closure $restoreScript='/resources/features/scoped-backup/restore-upload.js'):WordPressScopedBackups
    {
        $policy=new BackupScopePolicy($accounts->currentAccounts(),$accounts->schoolScope(),$permissions);
        $eligible=static function(int $actor,string $id)use($catalog,$permissions,$features):bool{
            if(!$catalog->isFrozen()||!$features->isEnabled(AddonCapabilityKeys::FEATURE_KEY))return false;
            $entry=$catalog->find($id);if(!$entry?->isAccepted())return false;
            foreach($entry->manifest()->consolePages() as $page){if($permissions->can($actor,AddonCapabilityKeys::capabilityKey($page->capability())))return true;}
            return false;
        };
        $service=new WordPressScopedBackups($policy,$settings,$addons,$eligible,$contexts,$judgeFactory);
        $page=new ScopedBackupPage($service,$accounts->currentAccounts(),$accounts->actionUrls(),$accounts->actionSecurity(),$accounts->consolePages(),$service,$restoreScript);
        $accounts->routeHandlers()->register('console.backups',$page);
        $accounts->actionHandlers()->register('oj_scoped_backup_download',new ScopedBackupAction($accounts->actionGuard(),$service,$accounts->consolePages()));
        $accounts->actionHandlers()->register(ScopedBackupRestoreAction::NAME,new ScopedBackupRestoreAction($accounts->actionGuard(),$service,$accounts->consolePages(),$page));
        return $service;
    }
}
