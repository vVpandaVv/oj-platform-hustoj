<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\SchemaOwnership;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsManager;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SystemOperationPolicy;
use DomainException;

final class WordPressPluginBackups implements \CodingPanda\OjPlatform\Modules\Migration\Contract\PluginBackups, \CodingPanda\OjPlatform\Modules\Migration\Contract\BackupOwnershipApproval
{
    public function __construct(private DefinitionRegistry $schemas, private SchemaOwnership $ownership,
        private SettingsManager $settings, private \Closure $addons, private SystemOperationPolicy $operations) {}

    public function available(): bool
    {
        return function_exists('has_action') && has_action('admin_post_oj_plugin_backup_download');
    }

    public function allowed(): bool
    {
        return function_exists('current_user_can') && current_user_can('manage_options')
            && function_exists('is_multisite') && !is_multisite();
    }

    public function choices(): array
    {
        if (!$this->allowed()) { return []; }
        $active = (array)get_option('active_plugins',[]);
        $out = ['oj-platform'=>['label'=>'OJ Platform', 'limits'=>'수업·그룹·대회·문제 관리·제출 연결·쪽지를 포함합니다. 계정·권한·시스템 키와 HUSTOJ 원본은 제외합니다. 삭제된 비밀번호 수업은 복구 후 가입 비밀번호를 다시 설정하세요.']];
        foreach (($this->addons)() as $id=>$config) {
            if (in_array($config['entry'],$active,true)) { $out[$id] = $config; }
        }
        return $out;
    }

    public function download(array $plugins): string
    {
        $data = $this->archive()->download($plugins);
        $this->audit('download',get_current_user_id(),$plugins);
        return $data;
    }

    public function recover(string $file, int $actor, ?string $confirmation): array
    {
        if ($confirmation !== null) {
            foreach (['migration','classes','groups','contests','problems','submissions','messaging','research','addons'] as $module) {
                if ($this->operations->isModuleWriteFrozen($module)) { throw new DomainException('데이터 전환으로 쓰기가 동결되어 있습니다. 전환을 마친 뒤 다시 검사하세요.'); }
            }
        }
        $result = $this->archive()->recover($file,$actor,$confirmation);
        if ($confirmation !== null) {
            // The transaction has committed. A cache hook must never invite a second restore.
            try { $this->audit('restore',$actor,$result['plugins']); }
            catch (\Throwable) { $result['warnings'][] = '감사 로그를 기록하지 못했습니다.'; }
            try { $this->invalidate($result['cache']); }
            catch (\Throwable) { $result['warnings'][] = '일부 캐시를 갱신하지 못했습니다. 사이트 캐시를 비운 뒤 확인하세요.'; }
        }
        unset($result['cache']);
        return $result;
    }

    public function ownershipReview(): array
    {
        if (!$this->allowed()) { throw new DomainException('사이트 운영자 권한이 필요합니다.'); }
        if (!isset($this->choices()['oj-ai-dashboard'])) { return ['available'=>false]; }
        global $wpdb;
        $install = $this->settings->read('installation_id')->value();
        if (!$wpdb->dbh instanceof \mysqli || !is_string($install)) { throw new DomainException('현재 설치의 DB 연결을 확인하세요.'); }
        $snapshot = $this->settings->read('backup_ownership', []);
        $candidate = AiDashboardBackupBinding::pinForReview($wpdb->dbh,$install,$wpdb->prefix);
        $approved = false;
        try { AiDashboardBackupBinding::assertBound($wpdb->dbh,$install,$wpdb->prefix,false,is_array($snapshot->value())?$snapshot->value():null); $approved=true; }
        catch (DomainException) {}
        return ['available'=>true,'candidate'=>$candidate,'revision'=>$snapshot->revision(),'approved'=>$approved,
            'installation'=>$install,'sitePrefix'=>$wpdb->prefix];
    }

    public function approveOwnership(int $actor, string $candidate, int $revision): void
    {
        if (!$this->allowed() || $actor < 1 || $actor !== get_current_user_id()) { throw new DomainException('사이트 운영자 권한이 필요합니다.'); }
        $review = $this->ownershipReview();
        if (!($review['available'] ?? false) || $revision !== $review['revision'] || !hash_equals($review['candidate'],$candidate)) {
            throw new DomainException('설치 원장 또는 승인 화면이 바뀌었습니다. 다시 확인한 뒤 승인하세요.');
        }
        // A stale approval is not silently replaced: the operator explicitly reviewed this exact candidate.
        $this->settings->save('backup_ownership',['binding'=>$candidate,'installation'=>$review['installation'],
            'sitePrefix'=>$review['sitePrefix'],'actor'=>$actor,'approvedAt'=>gmdate('Y-m-d\TH:i:s\Z')],$revision);
        $this->audit('ownership_approved',$actor,['oj-ai-dashboard']);
    }

    private function archive(): PluginDataArchive
    {
        if (!$this->allowed()) { throw new DomainException('단일 사이트 관리자 권한이 필요합니다.'); }
        global $wpdb;
        $db = $wpdb->dbh;
        $prefix = (string)$wpdb->prefix;
        $install = $this->settings->read('installation_id')->value();
        if (!$db instanceof \mysqli || !is_string($install) || !preg_match('/^[a-f0-9]{32}$/D',$install)
            || !preg_match('/^[A-Za-z0-9_]*$/D',$prefix) || !function_exists('openssl_encrypt')) {
            throw new DomainException('완료된 OJ 설치와 PHP mysqli·OpenSSL이 필요합니다.');
        }
        $catalog = [];
        foreach ($this->schemas->all() as $schema) {
            if (in_array($schema->owner()->value(),['classes','groups','contests','problems','submissions','messaging'],true)) {
                $columns = array_map(static fn($column)=>$column->name(),$schema->columns());
                $catalog['oj-platform'][$schema->key()] = ['table'=>$schema->key(),'where'=>'1=1','owner'=>$this->ownership->create($install,$schema),
                    'projection'=>array_values(array_diff($columns,['password_hash']))];
            }
        }
        $choices = $this->choices();
        foreach ($choices as $id=>$cfg) {
            if ($id === 'oj-platform') { continue; }
            foreach (array_unique(array_merge($cfg['tables'],array_keys($cfg['table_columns'] ?? []))) as $suffix) {
                $catalog[$id][$suffix] = ['table'=>$prefix.$suffix,'where'=>'1=1','projection'=>$cfg['table_columns'][$suffix] ?? null];
            }
            foreach ($cfg['absolute_tables'] ?? [] as $name) {
                $scope = ['table'=>$name,'where'=>'1=1','site_prefix'=>$prefix];
                if ($id === 'oj-ml-playgrounds') { $scope['ml_bound'] = true; }
                if ($id === 'oj-ai-dashboard') {
                    $scope['binding'] = fn(bool $lock): string => AiDashboardBackupBinding::assertBound($db,$install,$prefix,$lock,
                        is_array($approval=$this->settings->read('backup_ownership',[])->value())?$approval:null);
                }
                if ($schema = $this->schemas->find($name)) { $scope['owner'] = $this->ownership->create($install,$schema); }
                $catalog[$id][$name] = $scope;
            }
            if ($cfg['options']) {
                $catalog[$id]['options'] = ['table'=>$prefix.'options','where'=>'option_name IN ('.self::constants($cfg['options']).')',
                    'natural_key'=>'option_name','omit'=>'option_id','cache'=>'option','cache_key'=>'option_name'];
            }
            $postWhere = [];
            if ($cfg['post_types']) { $postWhere[] = "(post_password='' AND post_status NOT IN ('trash','auto-draft') AND BINARY post_type IN (".self::constants($cfg['post_types']).'))'; }
            if (!empty($cfg['design_kind'])) { $postWhere[] = "(post_type='oj_lab_design' AND post_status='private' AND post_password='' AND BINARY post_excerpt IN (".self::constants([$cfg['design_kind']]).'))'; }
            if ($postWhere) {
                $where = '('.implode(' OR ',$postWhere).')';
                $catalog[$id]['posts'] = ['table'=>$prefix.'posts','where'=>$where,'cache'=>'post','cache_key'=>'ID'];
                if (!empty($cfg['meta_keys'])) {
                    $catalog[$id]['postmeta'] = ['table'=>$prefix.'postmeta','where'=>"post_id IN (SELECT ID FROM `{$prefix}posts` WHERE $where) AND meta_key IN (".self::constants($cfg['meta_keys']).')','cache'=>'post','cache_key'=>'post_id'];
                }
            }
        }
        $key = hash_hkdf('sha256',wp_salt('auth'),32,'oj-plugin-data-v1',implode(':',[$install, DB_NAME,$prefix,get_current_blog_id()]));
        return new PluginDataArchive($db,$catalog,$key,static function(array $plugins) use ($choices):array {
            $versions = [];
            foreach ($plugins as $id) {
                $v = $id === 'oj-platform' ? OJ_PLATFORM_VERSION : get_file_data(WP_PLUGIN_DIR.'/'.$choices[$id]['entry'],['version'=>'Version'])['version'];
                if (!is_string($v) || $v === '') { throw new DomainException('플러그인 버전을 확인하지 못했습니다: '.$id); }
                $versions[$id] = $v;
            }
            return $versions;
        });
    }

    private static function constants(array $items): string
    {
        foreach ($items as $item) {
            if (!is_string($item) || !preg_match('/^[a-zA-Z0-9_:-]+$/D',$item)) { throw new DomainException('백업 범위 등록을 확인하세요.'); }
        }
        return "'".implode("','",$items)."'";
    }

    private function invalidate(array $cache): void
    {
        foreach (array_unique($cache['post'] ?? []) as $id) { clean_post_cache((int)$id); wp_cache_delete((int)$id,'post_meta'); }
        if (isset($cache['option'])) {
            foreach (array_unique(array_merge($cache['option'],['alloptions','notoptions'])) as $key) { wp_cache_delete($key,'options'); }
        }
    }

    private function audit(string $event,int $actor,array $plugins): void
    {
        error_log('[OJ Platform audit] '.json_encode(['event'=>'plugin_backup_'.$event,'actor'=>$actor,'plugins'=>$plugins],JSON_THROW_ON_ERROR));
    }
}
