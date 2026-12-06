<?php

declare(strict_types=1);

namespace ReadContents\Library\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssetBundleDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsoleMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonConsolePageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonManifestBuilderV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicMenuDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonPublicPageDefinitionV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
use ReadContents\Library\Editor\Content\TopicSharing;

final class ReadContentsLibraryAddon
{
    public static function register(AddonRegistrationGatewayV1 $gateway): void
    {
        $gateway->register(AddonRoutes::ADDON_ID, static function (AddonManifestBuilderV1 $builder): void {
            $builder->manifest(
                AddonRoutes::NAMESPACE,
                READCONTENTS_LIBRARY_VERSION,
                READCONTENTS_LIBRARY_FILE,
                '>=2.18.0 <3.0.0',
                '^1.17',
                '읽기자료 라이브러리',
                'readcontents-library/support'
            );

            $builder->capability(new AddonCapabilityDefinitionV1(
                AddonRoutes::CAPABILITY_VIEW,
                '읽기자료 열람',
                'learner'
            ));
            if (method_exists($builder, 'registerLearningWorkspace')) {
                $builder->registerLearningWorkspace('읽기자료', [WorkspaceProvider::class, 'query'], false);
            }
            if (method_exists($builder, 'registerParticipationResources')) {
                $builder->registerParticipationResources([ParticipationResources::class, 'query']);
            }
            $builder->capability(new AddonCapabilityDefinitionV1(
                AddonRoutes::CAPABILITY_EDIT,
                '읽기자료 콘텐츠 편집',
                'educator'
            ));
            $builder->capability(new AddonCapabilityDefinitionV1(
                AddonRoutes::CAPABILITY_PUBLISH,
                '읽기자료 공개 전환',
                'operator'
            ));

            $builder->assetBundle(new AddonAssetBundleDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.public_styles',
                'readcontents-library-public-styles',
                ['assets/readcontents-library.css', 'assets/editor/public.css', 'assets/reader-theme.css', 'assets/reader-layout.css'],
                [],
                [],
                READCONTENTS_LIBRARY_VERSION
            ));
            $builder->assetBundle(new AddonAssetBundleDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.editor_styles',
                'readcontents-library-editor-styles',
                ['assets/editor/admin.css', 'assets/editor/workspace-layout.css'],
                [],
                [],
                READCONTENTS_LIBRARY_VERSION
            ));

            $builder->publicPage(new AddonPublicPageDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.library',
                AddonRoutes::BASE_PATH,
                new LibraryPageHandler(),
                AddonRoutes::CAPABILITY_VIEW,
                ['addon.' . AddonRoutes::NAMESPACE . '.public_styles']
            ));
            $builder->publicPage(new AddonPublicPageDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.topic',
                AddonRoutes::BASE_PATH . '/{topic_id}',
                new TopicPageHandler(),
                AddonRoutes::CAPABILITY_VIEW,
                ['addon.' . AddonRoutes::NAMESPACE . '.public_styles']
            ));
            $builder->publicPage(new AddonPublicPageDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.topic_overview',
                AddonRoutes::BASE_PATH . '/topic/{topic_slug}',
                new TopicOverviewPageHandler(),
                AddonRoutes::CAPABILITY_VIEW,
                ['addon.' . AddonRoutes::NAMESPACE . '.public_styles']
            ));
            if ($builder instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextManifestBuilderV1) {
                $builder->chatContextProvider(new \CodingPanda\OjPlatform\AddonApi\V1\AddonChatContextProviderDefinitionV1(
                    'addon.readcontents_library.chat', ['addon.readcontents_library.topic','addon.readcontents_library.library','addon.readcontents_library.topic_overview'], new ChatContextProvider()));
            }
            $builder->publicMenu(new AddonPublicMenuDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.menu',
                '읽기자료',
                // D-011: 읽기자료 sits in the 수업 group for learners and teachers.
                'classes',
                'addon.' . AddonRoutes::NAMESPACE . '.library',
                AddonRoutes::CAPABILITY_VIEW,
                40,
                'learner',
                true,
                // D-010 9장: the learner menu entry is on by default.
                true
            ));

            $builder->consolePage(new AddonConsolePageDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.console_list',
                AddonRoutes::CONSOLE_BASE_PATH,
                new ConsoleLessonListPageHandler(),
                AddonRoutes::CAPABILITY_EDIT,
                ['addon.' . AddonRoutes::NAMESPACE . '.editor_styles']
            ));
            $builder->consolePage(new AddonConsolePageDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.console_edit',
                AddonRoutes::CONSOLE_BASE_PATH . '/{topic_id}',
                new ConsoleLessonEditPageHandler(),
                AddonRoutes::CAPABILITY_EDIT,
                ['addon.' . AddonRoutes::NAMESPACE . '.editor_styles']
            ));
            // D-011: one console menu (수업 › 수업 도구 › 읽기자료). The edit
            // page is reached from the list and keeps this menu highlighted.
            $builder->consoleMenu(new AddonConsoleMenuDefinitionV1(
                'addon.' . AddonRoutes::NAMESPACE . '.console_menu',
                '읽기자료',
                'classes',
                'addon.' . AddonRoutes::NAMESPACE . '.console_list',
                AddonRoutes::CAPABILITY_EDIT,
                40
            ));
            // D-013: keep the runtime so topics can use the school gateway
            // (Addon API 1.14). Older platforms: TopicSharing keeps the old rules.
            if (method_exists($builder, 'onReady')) {
                $builder->onReady(static function (\CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1 $runtime): void {
                    if ('accepted' === $runtime->snapshot()->status()) {
                        TopicSharing::connect($runtime);
                        ParticipationResources::connect($runtime);
                    }
                });
            }
        });
    }
}
