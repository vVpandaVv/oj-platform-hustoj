<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonActivityProviderDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonAssetBundleDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleLocalNavItemV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsolePageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonIntegrationManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPrivacyDataDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicPageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSiteAssetDefinitionV1;
use LogicException;

/** @internal */
final class AddonManifestBuilder implements AddonManifestBuilderV1, AddonConsoleLocalNavBuilderV1, AddonIntegrationManifestBuilderV1, \CodingPanda\OjPlatform\AddonApi\V1\AddonNativeLearningManifestBuilderV1, \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextManifestBuilderV1, \CodingPanda\OjPlatform\AddonApi\V1\AddonLearningWorkspaceManifestBuilderV1, \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowManifestBuilderV1, \CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationManifestBuilderV1
{
    /** @var array<string, string>|null */
    private ?array $metadata = null;
    /** @var list<AddonCapabilityDefinitionV1> */
    private array $capabilities = [];
    /** @var list<AddonConsolePageDefinitionV1> */
    private array $consolePages = [];
    /** @var list<AddonPublicPageDefinitionV1> */
    private array $publicPages = [];
    /** @var list<AddonConsoleMenuDefinitionV1> */
    private array $consoleMenus = [];
    /** @var list<AddonConsoleLocalNavItemV1> */
    private array $consoleLocalNav = [];
    /** @var list<AddonPublicMenuDefinitionV1> */
    private array $publicMenus = [];
    /** @var list<AddonAssetBundleDefinitionV1> */
    private array $assetBundles = [];
    /** @var list<AddonAiTaskDefinitionV1> */
    private array $aiTasks = [];
    /** @var list<AddonActivityProviderDefinitionV1> */
    private array $activityProviders = [];
    /** @var list<AddonSiteAssetDefinitionV1> */
    private array $siteAssets = [];
    /** @var list<AddonPrivacyDataDefinitionV1> */
    private array $privacyData = [];
    /** @var list<\CodingPanda\OjPlatform\AddonApi\V1\AddonNativeLearningProviderDefinitionV1> */
    private array $nativeLearningProviders = [];
    private ?array $learningWorkspace = null;
    private ?\Closure $assessmentWorkflowSource = null;
    private ?\Closure $participationSource = null;
    private ?\Closure $participationResources = null;
    private array $chatContextProviders = [];
    /** @var callable(\CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1): void|null */
    private $onReady = null;
    private bool $closed = false;

    public function onReady(callable $callback): void
    {
        $this->assertOpen();
        if ($this->onReady !== null) {
            throw new LogicException('An addon ready callback may be declared only once.');
        }
        $this->onReady = $callback;
    }

    /** @return (callable(\CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1): void)|null */
    public function onReadyCallback(): ?callable
    {
        return $this->onReady;
    }

    public function manifest(
        string $namespace,
        string $version,
        string $pluginFile,
        string $requiresPlatform,
        string $requiresAddonApi,
        string $diagnosticLabel,
        string $supportReference
    ): void {
        $this->assertOpen();
        if ($this->metadata !== null) {
            throw new LogicException('An addon manifest may be declared only once.');
        }
        $this->metadata = compact(
            'namespace',
            'version',
            'pluginFile',
            'requiresPlatform',
            'requiresAddonApi',
            'diagnosticLabel',
            'supportReference'
        );
    }

    public function capability(AddonCapabilityDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->capabilities[] = $definition;
    }

    public function consolePage(AddonConsolePageDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->consolePages[] = $definition;
    }

    public function publicPage(AddonPublicPageDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->publicPages[] = $definition;
    }

    public function consoleMenu(AddonConsoleMenuDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->consoleMenus[] = $definition;
    }

    public function consoleLocalNav(AddonConsoleLocalNavItemV1 $definition): void
    {
        $this->assertOpen();
        $this->consoleLocalNav[] = $definition;
    }

    public function publicMenu(AddonPublicMenuDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->publicMenus[] = $definition;
    }

    public function assetBundle(AddonAssetBundleDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->assetBundles[] = $definition;
    }

    public function aiTask(AddonAiTaskDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->aiTasks[] = $definition;
    }

    public function activityProvider(AddonActivityProviderDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->activityProviders[] = $definition;
    }

    public function siteAsset(AddonSiteAssetDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->siteAssets[] = $definition;
    }

    public function privacyData(AddonPrivacyDataDefinitionV1 $definition): void
    {
        $this->assertOpen();
        $this->privacyData[] = $definition;
    }

    public function nativeLearningProvider(\CodingPanda\OjPlatform\AddonApi\V1\AddonNativeLearningProviderDefinitionV1 $definition): void
    {
        $this->assertOpen();
        if (count($this->nativeLearningProviders) >= 4) { throw new LogicException('An addon may declare at most four native catalogs.'); }
        $this->nativeLearningProviders[] = $definition;
    }

    public function chatContextProvider(\CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextProviderDefinitionV1 $definition): void
    {
        $this->assertOpen();
        if (count($this->chatContextProviders)>=4) { throw new LogicException('An addon may declare at most four chat context providers.'); }
        $this->chatContextProviders[]=$definition;
    }

    public function registerLearningWorkspace(string $label, callable $provider, bool $assessments = true): void
    {
        $this->assertOpen();
        $label = trim($label);
        if ($this->learningWorkspace !== null || $label === '' || strlen($label) > 180 || preg_match('/[[:cntrl:]<>]/u', $label) !== 0) {
            throw new LogicException('Invalid or duplicate learning workspace provider.');
        }
        $this->learningWorkspace = ['label' => $label, 'query' => \Closure::fromCallable($provider), 'assessments' => $assessments];
    }

    public function registerAssessmentWorkflowSource(callable $loader): void
    {
        $this->assertOpen();
        if ($this->assessmentWorkflowSource !== null) { throw new LogicException('An assessment workflow source may be declared only once.'); }
        $this->assessmentWorkflowSource = \Closure::fromCallable($loader);
    }

    public function registerParticipationSource(callable $authorizer): void
    {
        $this->assertOpen();
        if ($this->participationSource !== null) { throw new LogicException('Participation source already registered.'); }
        $this->participationSource = \Closure::fromCallable($authorizer);
    }

    public function registerParticipationResources(callable $resolver): void
    {
        $this->assertOpen();
        if ($this->participationResources !== null) { throw new LogicException('Participation resources already registered.'); }
        $this->participationResources = \Closure::fromCallable($resolver);
    }

    public function close(): AddonManifest
    {
        $this->assertOpen();
        $this->closed = true;
        if ($this->metadata === null) {
            throw new LogicException('The addon manifest declaration is missing.');
        }

        return new AddonManifest(
            $this->metadata['namespace'],
            $this->metadata['version'],
            $this->metadata['pluginFile'],
            $this->metadata['requiresPlatform'],
            $this->metadata['requiresAddonApi'],
            $this->metadata['diagnosticLabel'],
            $this->metadata['supportReference'],
            $this->capabilities,
            $this->consolePages,
            $this->publicPages,
            $this->consoleMenus,
            $this->publicMenus,
            $this->assetBundles,
            $this->aiTasks,
            $this->consoleLocalNav,
            $this->activityProviders,
            $this->siteAssets,
            $this->privacyData,
            $this->nativeLearningProviders,
            $this->chatContextProviders,
            $this->learningWorkspace,
            $this->assessmentWorkflowSource,
            $this->participationSource,
            $this->participationResources
        );
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new LogicException('The addon manifest builder is closed.');
        }
    }
}
