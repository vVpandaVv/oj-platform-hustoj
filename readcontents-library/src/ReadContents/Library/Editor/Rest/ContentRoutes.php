<?php
/**
 * REST routes for content hierarchy and lesson documents.
 *
 * @package ReadContentsLibrary\Rest
 */

declare(strict_types=1);

namespace ReadContents\Library\Editor\Rest;

use ReadContents\Library\Editor\Content\ContentAccessPolicy;
use ReadContents\Library\Editor\Content\ContentRevisionConflict;
use ReadContents\Library\Editor\Content\ContentNode;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use ReadContents\Library\Addon\AddonRoutes;
use ReadContents\Library\Editor\Content\ContentNodeType;
use ReadContents\Library\Editor\Content\ContentStatus;
use ReadContents\Library\Editor\Content\TopicSharing;
use ReadContents\Library\Editor\ImportExport\ContentPackageService;
use ReadContents\Library\Editor\ImportExport\ServerPackageImporter;
use ReadContents\Library\Editor\Migration\ContentReimportService;
use ReadContents\Library\Editor\Storage\ContentRepository;
use InvalidArgumentException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class ContentRoutes
{
    public const REST_NAMESPACE = 'readcontents-library/v1';

    private readonly ContentAccessPolicy $accessPolicy;

    private readonly TopicSharing $sharing;

    /** @var array<string, array<string, mixed>> */
    private array $permissionSummaries = [];

    public function __construct(private readonly ContentRepository $repository, ?TopicSharing $sharing = null)
    {
        $this->accessPolicy = new ContentAccessPolicy(fn (string $id): ?ContentNode => $this->repository->getNode($id));
        $this->sharing = $sharing ?? new TopicSharing(fn (string $id): ?ContentNode => $this->repository->getNode($id));
    }

    public function register(): void
    {
        foreach ([
            '/packages/server' => [WP_REST_Server::READABLE, 'serverPackages'],
            '/packages/server/preview' => [WP_REST_Server::CREATABLE, 'previewServerPackage'],
            '/packages/server/start' => [WP_REST_Server::CREATABLE, 'startServerPackage'],
            '/packages/server/(?P<job>[a-f0-9-]{36})/step' => [WP_REST_Server::CREATABLE, 'stepServerPackage'],
            '/packages/server/(?P<job>[a-f0-9-]{36})/control' => [WP_REST_Server::CREATABLE, 'controlServerPackage'],
        ] as $route => [$methods, $callback]) {
            register_rest_route(self::REST_NAMESPACE, $route, [
                'methods' => $methods,
                'callback' => [$this, $callback],
                'permission_callback' => [$this, 'canImportServerPackages'],
            ]);
        }
        register_rest_route(
            self::REST_NAMESPACE,
            '/topics',
            [
                [
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => [$this, 'listTopics'],
                    'permission_callback' => [$this, 'canReadContent'],
                ],
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'createTopic'],
                    'permission_callback' => [$this, 'canManageContent'],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/topics/(?P<id>[\d]+)/tree',
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'getTopicTree'],
                'permission_callback' => [$this, 'canReadContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/topics/(?P<id>[\d]+)/permissions',
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'getTopicPermissions'],
                'permission_callback' => [$this, 'canReadContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/topics/(?P<id>[\d]+)/package',
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'exportTopicPackage'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/nodes/(?P<id>[\d]+)/package',
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'exportNodePackage'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/packages/preview',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'previewPackage'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/packages/preview-zip',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'previewZipPackage'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/packages/import',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'importPackage'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/packages/import-zip',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'importZipPackage'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/nodes',
            [
                [
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => [$this, 'listNodes'],
                    'permission_callback' => [$this, 'canReadContent'],
                ],
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'createNode'],
                    'permission_callback' => [$this, 'canManageContent'],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/nodes/bulk-status',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'bulkUpdateNodeStatus'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/nodes/(?P<id>[\d]+)',
            [
                [
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => [$this, 'getNode'],
                    'permission_callback' => [$this, 'canReadContent'],
                ],
                [
                    'methods' => WP_REST_Server::EDITABLE,
                    'callback' => [$this, 'updateNode'],
                    'permission_callback' => [$this, 'canManageContent'],
                ],
                [
                    'methods' => WP_REST_Server::DELETABLE,
                    'callback' => [$this, 'archiveNode'],
                    'permission_callback' => [$this, 'canManageContent'],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/nodes/(?P<id>[\d]+)/delete',
            [
                'methods' => WP_REST_Server::DELETABLE,
                'callback' => [$this, 'deleteNode'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/nodes/(?P<id>[\d]+)/restore',
            [
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => [$this, 'restoreNode'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/lessons/(?P<id>[\d]+)/document',
            [
                [
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => [$this, 'getLessonDocument'],
                    'permission_callback' => [$this, 'canReadContent'],
                ],
                [
                    'methods' => WP_REST_Server::EDITABLE,
                    'callback' => [$this, 'saveLessonDocument'],
                    'permission_callback' => [$this, 'canManageContent'],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/lessons/(?P<id>[\d]+)/document/reset',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'resetLessonDocument'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/nodes/(?P<id>[\d]+)/reimport-from-json',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'reimportLessonFromJson'],
                'permission_callback' => [$this, 'canImportServerPackages'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/nodes/reimport-all-from-json',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'reimportAllLessonsFromJson'],
                'permission_callback' => [$this, 'canImportServerPackages'],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/media',
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'uploadMedia'],
                'permission_callback' => [$this, 'canManageContent'],
            ]
        );
    }

    public function canReadContent(): bool
    {
        return current_user_can(AddonCapabilityKeyV1::wordpress(AddonRoutes::CAPABILITY_VIEW))
            || $this->canViewPrivateContent();
    }

    public function canImportServerPackages(): bool
    {
        return $this->canManageContent() && $this->canPublishContent();
    }

    private function serverImporter(): ServerPackageImporter
    {
        return new ServerPackageImporter($this->packageService());
    }

    /** Package import/export bound to the D-013 topic rules (guard existing topics, register new ones). */
    private function packageService(): ContentPackageService
    {
        return new ContentPackageService(
            $this->repository,
            fn (ContentNode $topic) => $this->assertCanEditNode($topic),
            fn (ContentNode $topic) => $this->sharing->register($this->currentUserId(), $topic)
        );
    }

    private function currentUserId(): int
    {
        return function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
    }

    /**
     * D-013: only the topic's creator and co-editors change it (any node in it).
     * Recorded authors remain protected even without the school gateway.
     */
    private function assertCanEditNode(?ContentNode $node): void
    {
        if ($node && $this->canManageContent() && $this->sharing->canEdit($this->currentUserId(), $node)) {
            return;
        }

        throw new ContentPermissionException(
            __('이 읽기자료를 고칠 권한이 없습니다. 만든 교사와 공동 편집자만 고칠 수 있습니다.', 'readcontents-library')
        );
    }

    /** Drafts and the full tree: editors of this topic only. */
    private function canSeePrivateNode(?ContentNode $node): bool
    {
        return $node && $this->canViewPrivateContent() && $this->sharing->canEdit($this->currentUserId(), $node);
    }

    /** Published content within the topic's sharing scope. */
    private function canReadPublishedNode(?ContentNode $node): bool
    {
        return $node && $this->accessPolicy->isPubliclyReadable($node) && $this->sharing->canRead($this->currentUserId(), $node);
    }

    public function serverPackages(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(fn (): array => $this->serverImporter()->info());
    }

    public function previewServerPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(fn (): array => $this->serverImporter()->preview((string) $request->get_param('fileName')));
    }

    public function startServerPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(fn (): array => $this->serverImporter()->start(
            (string) $request->get_param('fileName'),
            (string) $request->get_param('fingerprint'),
            is_array($request->get_param('options')) ? $request->get_param('options') : [],
            (string) $request->get_param('requestId')
        ));
    }

    public function stepServerPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(fn (): array => $this->serverImporter()->step((string) $request['job'], (int) $request->get_param('cursor')));
    }

    public function controlServerPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(fn (): array => $this->serverImporter()->control((string) $request['job'], (string) $request->get_param('action')));
    }

    public function canManageContent(): bool
    {
        return current_user_can(AddonCapabilityKeyV1::wordpress(AddonRoutes::CAPABILITY_EDIT));
    }

    public function canPublishContent(): bool
    {
        return current_user_can(AddonCapabilityKeyV1::wordpress(AddonRoutes::CAPABILITY_PUBLISH));
    }

    public function canViewPrivateContent(): bool
    {
        return $this->canManageContent() || $this->canPublishContent();
    }

    /** @return array<string, mixed> */
    private function nodePermissions(ContentNode $node): array
    {
        $topic = $this->sharing->topicOf($node);
        $key = $topic?->id ?? ('orphan|' . $node->id);
        return $this->permissionSummaries[$key] ??= [
            'canEdit' => $this->canManageContent() && $this->sharing->canEdit($this->currentUserId(), $node),
            'canManageEditors' => $this->canManageContent() && $this->sharing->canManageEditors($this->currentUserId(), $node),
            'owner' => $this->sharing->owner($node),
        ];
    }

    /** @return array<string, mixed> */
    private function nodeArray(ContentNode $node): array
    {
        return $node->toArray() + ['permissions' => $this->nodePermissions($node)];
    }

    /** Add caller-specific permissions only to hierarchy nodes, never document metadata. */
    private function treePermissions(array $tree): array
    {
        $topic = $this->repository->getNode((string) ($tree['topic']['id'] ?? ''));
        $permissions = $topic && ContentNodeType::TOPIC === $topic->type ? $this->nodePermissions($topic)
            : ['canEdit' => false, 'canManageEditors' => false, 'owner' => null];
        // The repository built this hierarchy under one topic. Its descendants
        // inherit one decision without undoing the catalog's batched queries.
        $decorate = static fn (array $data): array => $data + ['permissions' => $permissions];
        if (is_array($tree['topic'] ?? null)) $tree['topic'] = $decorate($tree['topic']);
        foreach ($tree['chapters'] ?? [] as $ci => $chapter) {
            if (is_array($chapter['chapter'] ?? null)) $tree['chapters'][$ci]['chapter'] = $decorate($chapter['chapter']);
            foreach ($chapter['sections'] ?? [] as $si => $section) {
                if (is_array($section['section'] ?? null)) $tree['chapters'][$ci]['sections'][$si]['section'] = $decorate($section['section']);
                foreach ($section['lessons'] ?? [] as $li => $lesson) {
                    $tree['chapters'][$ci]['sections'][$si]['lessons'][$li] = $decorate($lesson);
                }
            }
        }
        return $tree;
    }

    public function getTopicPermissions(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(function () use ($request): array {
            $topic = $this->repository->getNode((string) $request['id']);
            $this->assertReadableNode($topic);
            if (ContentNodeType::TOPIC !== $topic->type) {
                throw new InvalidArgumentException(__('주제를 선택한 뒤 편집 권한을 확인해 주세요.', 'readcontents-library'));
            }
            $html = $this->canManageContent()
                ? $this->sharing->panelHtml($this->currentUserId(), $topic, AddonRoutes::consoleEditPath($topic->id)) : '';
            unset($this->permissionSummaries[$topic->id]);
            return $this->nodePermissions($topic) + ['sharingHtml' => $html, 'available' => $this->sharing->available()];
        });
    }

    public function listTopics(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $filters = [
                    'type' => ContentNodeType::TOPIC->value,
                    'includeArchived' => $this->canViewPrivateContent() && $request->get_param('includeArchived'),
                ];

                if (! $this->canViewPrivateContent()) {
                    $filters['status'] = ContentStatus::PUBLISHED->value;
                }

                $topics = [];
                foreach ($this->repository->catalogNodes($filters) as $topic) {
                    if ($this->canSeePrivateNode($topic) || $this->canReadPublishedNode($topic)) $topics[] = $topic;
                }

                if ($request->get_param('includeTree')) {
                    $trees = $this->repository->buildTopicTrees($topics);
                    foreach ($topics as $i => $topic) {
                        if (!$this->canSeePrivateNode($topic)) $trees[$i] = $this->publishedTree($trees[$i]);
                        $trees[$i] = $this->treePermissions($trees[$i]);
                    }
                    return $trees;
                }

                return array_map($this->nodeArray(...), $topics);
            }
        );
    }

    public function createTopic(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $payload = $this->payload($request);
                $payload['type'] = ContentNodeType::TOPIC->value;
                $payload['parentId'] = null;
                $this->assertPublishPermission($this->accessPolicy->creationRequiresPublish($payload['status'] ?? null));
                $topic = $this->repository->createNode($payload);
                $this->sharing->register($this->currentUserId(), $topic);

                return $this->nodeArray($topic);
            },
            201
        );
    }

    public function getTopicTree(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $topic = $this->repository->getNode((string) $request['id']);
                $this->assertReadableNode($topic);

                $tree = $this->repository->buildTopicTree((string) $request['id']);

                return $this->treePermissions($this->canSeePrivateNode($topic) ? $tree : $this->publishedTree($tree));
            }
        );
    }

    public function exportTopicPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $this->assertCanEditNode($this->repository->getNode((string) $request['id']));

                return $this->packageService()->exportTopic((string) $request['id']);
            }
        );
    }

    public function exportNodePackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $this->assertCanEditNode($this->repository->getNode((string) $request['id']));

                return $this->packageService()->exportNode((string) $request['id']);
            }
        );
    }

    public function previewPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                ['package' => $package] = $this->packagePayloadAndOptions($request);

                return (new ContentPackageService($this->repository))->previewTopicPackage($package);
            }
        );
    }

    public function previewZipPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $package = $this->uploadedPackageFile($request);

                return (new ContentPackageService($this->repository))->previewZipPackage((string) $package['tmp_name']);
            }
        );
    }

    public function importPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                ['package' => $package, 'options' => $options] = $this->packagePayloadAndOptions($request);

                return $this->packageService()->importTopicPackage($package, $options);
            },
            201
        );
    }

    public function importZipPackage(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $package = $this->uploadedPackageFile($request);

                return $this->packageService()->importZipPackage(
                    (string) $package['tmp_name'],
                    $this->zipImportOptions($request)
                );
            },
            201
        );
    }

    public function listNodes(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $filters = [];

                if ($request->get_param('type')) {
                    $filters['type'] = (string) $request->get_param('type');
                }

                if ($request->get_param('parentId') || '0' === $request->get_param('parentId')) {
                    $filters['parentId'] = $request->get_param('parentId');
                }

                if ($this->canViewPrivateContent() && $request->get_param('status')) {
                    $filters['status'] = (string) $request->get_param('status');
                } elseif (! $this->canViewPrivateContent()) {
                    $filters['status'] = ContentStatus::PUBLISHED->value;
                }

                $filters['includeArchived'] = $this->canViewPrivateContent() && $request->get_param('includeArchived');
                $nodes = [];
                foreach ($this->repository->catalogNodes($filters) as $node) {
                    if ($this->canSeePrivateNode($node) || $this->canReadPublishedNode($node)) $nodes[] = $this->nodeArray($node);
                }
                return $nodes;
            }
        );
    }

    public function createNode(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $payload = $this->payload($request);
                $this->assertPublishPermission($this->accessPolicy->creationRequiresPublish($payload['status'] ?? null));
                $parent_id = $payload['parentId'] ?? null;
                if (is_scalar($parent_id) && '' !== (string) $parent_id) {
                    $this->assertCanEditNode($this->repository->getNode((string) $parent_id));
                }
                $node = $this->repository->createNode($payload);
                if (ContentNodeType::TOPIC === $node->type) {
                    $this->sharing->register($this->currentUserId(), $node);
                }

                return $this->nodeArray($node);
            },
            201
        );
    }

    public function getNode(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $node = $this->repository->getNode((string) $request['id']);
                $this->assertReadableNode($node);

                return $this->nodeArray($node);
            }
        );
    }

    public function updateNode(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $node = $this->repository->getNode((string) $request['id']);
                $payload = $this->payload($request);

                if ($node) {
                    $this->assertCanEditNode($node);
                    $next_parent = $payload['parentId'] ?? null;
                    if (is_scalar($next_parent) && '' !== (string) $next_parent && (string) $next_parent !== (string) $node->parentId) {
                        $this->assertCanEditNode($this->repository->getNode((string) $next_parent));
                    }
                    $this->assertPublishPermission($this->accessPolicy->statusChangeRequiresPublish($node, $payload['status'] ?? null));
                }

                return $this->nodeArray($this->repository->updateNode((string) $request['id'], $payload));
            }
        );
    }

    public function bulkUpdateNodeStatus(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $payload = $this->payload($request);
                $node_ids = $payload['nodeIds'] ?? null;
                $status = $payload['status'] ?? null;

                if (! is_array($node_ids)) {
                    throw new InvalidArgumentException(__('변경할 목차 항목을 선택해 주세요.', 'readcontents-library'));
                }

                $node_ids = array_values(
                    array_unique(
                        array_filter(
                            array_map(
                                static fn (mixed $node_id): string => trim((string) $node_id),
                                $node_ids
                            ),
                            static fn (string $node_id): bool => '' !== $node_id
                        )
                    )
                );

                if (! $node_ids) {
                    throw new InvalidArgumentException(__('변경할 목차 항목을 선택해 주세요.', 'readcontents-library'));
                }

                if (! is_string($status) || '' === trim($status)) {
                    throw new InvalidArgumentException(__('변경할 상태를 선택해 주세요.', 'readcontents-library'));
                }

                $nodes = [];

                foreach ($node_ids as $node_id) {
                    $node = $this->repository->getNode($node_id);

                    if (! $node) {
                        throw new InvalidArgumentException(__('Content node was not found.', 'readcontents-library'));
                    }

                    $this->assertCanEditNode($node);
                    $nodes[] = $node;
                }

                $this->assertPublishPermission(
                    $this->accessPolicy->bulkStatusChangeRequiresPublish($nodes, $status)
                );

                $updated = [];

                foreach ($nodes as $node) {
                    $updated[] = $this->nodeArray($this->repository->updateNode(
                        $node->id,
                        [
                            'status' => $status,
                        ]
                    ));
                }

                return [
                    'count' => count($updated),
                    'status' => $status,
                    'updated' => $updated,
                ];
            }
        );
    }

    public function archiveNode(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $node = $this->repository->getNode((string) $request['id']);
                $this->assertCanEditNode($node);
                $this->assertPublishPermission($this->accessPolicy->removalRequiresPublish($node));

                $result = $this->nodeArray($this->repository->archiveNode((string) $request['id']));
                $this->auditNodeAction('archived', $result);
                return $result;
            }
        );
    }

    public function deleteNode(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $node = $this->repository->getNode((string) $request['id']);
                $this->assertCanEditNode($node);
                $this->assertPublishPermission($this->accessPolicy->removalRequiresPublish($node));

                $result = $this->repository->deleteNode((string) $request['id']);
                if ($node && ContentNodeType::TOPIC === $node->type) {
                    $this->sharing->forget($node->id);
                }
                $this->auditNodeAction('deleted', $result['node'], $result['deleted']);
                return $result;
            }
        );
    }

    public function restoreNode(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $this->assertCanEditNode($this->repository->getNode((string) $request['id']));
                $result = $this->nodeArray($this->repository->restoreNode((string) $request['id']));
                $this->auditNodeAction('restored', $result);
                return $result;
            }
        );
    }

    private function auditNodeAction(string $action, array $node, array $deleted = []): void
    {
        if (function_exists('oj_log_audit_event')) {
            oj_log_audit_event('readcontents_node_' . $action, '읽기자료 항목: ' . $action, [
                'node_id' => $node['id'], 'node_type' => $node['type'], 'deleted' => $deleted,
            ], 'info');
        }
    }

    public function getLessonDocument(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $node = $this->repository->getNode((string) $request['id']);
                $this->assertReadableNode($node);

                return $this->repository->getLessonDocument((string) $request['id'])->toArray();
            }
        );
    }

    public function saveLessonDocument(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $this->assertCanEditNode($this->repository->getNode((string) $request['id']));

                return $this->repository->saveLessonDocument((string) $request['id'], $this->payload($request))->toArray();
            }
        );
    }

    public function resetLessonDocument(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $this->assertCanEditNode($this->repository->getNode((string) $request['id']));

                return $this->repository->resetLessonDocument((string) $request['id'])->toArray();
            }
        );
    }

    public function reimportLessonFromJson(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $this->assertCanEditNode($this->repository->getNode((string) $request['id']));

                return (new ContentReimportService($this->repository))->reimportLesson((string) $request['id']);
            }
        );
    }

    public function reimportAllLessonsFromJson(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            fn (): array => (new ContentReimportService($this->repository, fn (ContentNode $lesson) => $this->assertCanEditNode($lesson)))->reimportAllLessons()
        );
    }

    public function uploadMedia(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->respond(
            function () use ($request): array {
                $files = $request->get_file_params();
                $file = $files['file'] ?? null;

                if (! is_array($file) || empty($file['tmp_name'])) {
                    throw new InvalidArgumentException(__('업로드할 이미지, 영상, 오디오 또는 파일을 선택해 주세요.', 'readcontents-library'));
                }

                if (UPLOAD_ERR_OK !== (int) ($file['error'] ?? UPLOAD_ERR_OK)) {
                    throw new InvalidArgumentException(__('미디어 파일 업로드가 완료되지 않았습니다.', 'readcontents-library'));
                }

                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/image.php';
                require_once ABSPATH . 'wp-admin/includes/media.php';

                $field = 'rcis_media_upload';
                $_FILES[$field] = $file;

                try {
                    $attachment_id = media_handle_upload($field, 0);
                } finally {
                    unset($_FILES[$field]);
                }

                if (is_wp_error($attachment_id)) {
                    throw new InvalidArgumentException($attachment_id->get_error_message());
                }

                $url = wp_get_attachment_url((int) $attachment_id);

                if (! is_string($url) || '' === $url) {
                    throw new InvalidArgumentException(__('업로드한 미디어의 공개 주소를 확인하지 못했습니다.', 'readcontents-library'));
                }

                $name = sanitize_file_name((string) ($file['name'] ?? basename($url)));
                $mime_type = (string) get_post_mime_type((int) $attachment_id);

                return [
                    'id' => (int) $attachment_id,
                    'key' => (string) $attachment_id,
                    'appUrl' => $url,
                    'url' => $url,
                    'name' => '' !== $name ? $name : basename($url),
                    'size' => max(0, (int) ($file['size'] ?? 0)),
                    'type' => $mime_type,
                ];
            },
            201
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(WP_REST_Request $request): array
    {
        $json = $request->get_json_params();

        if (is_array($json)) {
            return $json;
        }

        return $request->get_params();
    }

    /**
     * @return array{package: array<string, mixed>, options: array<string, mixed>}
     */
    private function packagePayloadAndOptions(WP_REST_Request $request): array
    {
        $payload = $this->payload($request);

        if (isset($payload['package']) && is_array($payload['package'])) {
            return [
                'package' => $payload['package'],
                'options' => isset($payload['options']) && is_array($payload['options'])
                    ? $payload['options']
                    : [],
            ];
        }

        return [
            'package' => $payload,
            'options' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadedPackageFile(WP_REST_Request $request): array
    {
        $files = $request->get_file_params();
        $package = $files['package'] ?? null;

        if (! is_array($package) || empty($package['tmp_name'])) {
            throw new InvalidArgumentException(__('ZIP package file is required.', 'readcontents-library'));
        }

        if (UPLOAD_ERR_OK !== (int) ($package['error'] ?? UPLOAD_ERR_OK)) {
            throw new InvalidArgumentException(__('ZIP package upload failed.', 'readcontents-library'));
        }

        return $package;
    }

    /**
     * @return array<string, mixed>
     */
    private function zipImportOptions(WP_REST_Request $request): array
    {
        $policy = $request->get_param('lessonConflictPolicy');
        $policy_by_source_id = $this->zipLessonConflictPolicyMap($request);
        $options = [];

        $options['updateContainerTitles'] = $request->get_param('updateContainerTitles') ?? false;

        if (is_string($policy) && '' !== $policy) {
            $options['lessonConflictPolicy'] = $policy;
        }

        if ($policy_by_source_id) {
            $options['lessonConflictPolicyBySourceId'] = $policy_by_source_id;
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    private function zipLessonConflictPolicyMap(WP_REST_Request $request): array
    {
        $policy_by_source_id = $request->get_param('lessonConflictPolicyBySourceId');

        if (is_array($policy_by_source_id)) {
            return $policy_by_source_id;
        }

        if (! is_string($policy_by_source_id) || '' === trim($policy_by_source_id)) {
            return [];
        }

        $decoded = json_decode($policy_by_source_id, true);

        if (! is_array($decoded) || JSON_ERROR_NONE !== json_last_error()) {
            throw new InvalidArgumentException(__('중복 레슨 개별 처리 방식이 올바른 JSON 형식이 아닙니다.', 'readcontents-library'));
        }

        return $decoded;
    }

    /**
     * @param callable(): array<string, mixed>|array<int, mixed> $callback
     */
    private function respond(callable $callback, int $status = 200): WP_REST_Response|WP_Error
    {
        try {
            return new WP_REST_Response($callback(), $status);
        } catch (ContentRevisionConflict $exception) {
            return new WP_Error(
                'contents_editor_revision_conflict',
                $exception->getMessage(),
                [
                    'status' => 409,
                    'currentRevision' => $exception->currentRevision(),
                ]
            );
        } catch (ContentPermissionException $exception) {
            return new WP_Error(
                'contents_editor_publish_forbidden',
                $exception->getMessage(),
                [
                    'status' => 403,
                ]
            );
        } catch (InvalidArgumentException $exception) {
            return new WP_Error(
                'contents_editor_invalid_request',
                $exception->getMessage(),
                [
                    'status' => 400,
                ]
            );
        } catch (Throwable $exception) {
            return new WP_Error(
                'contents_editor_request_failed',
                $exception->getMessage(),
                [
                    'status' => 500,
                ]
            );
        }
    }

    private function assertReadableNode(?ContentNode $node): void
    {
        if (! $node) {
            throw new InvalidArgumentException(__('Content node was not found.', 'readcontents-library'));
        }

        if (! $this->canSeePrivateNode($node) && ! $this->canReadPublishedNode($node)) {
            throw new InvalidArgumentException(__('Content node is not public.', 'readcontents-library'));
        }
    }

    /**
     * @param array<string, mixed> $tree
     * @return array<string, mixed>
     */
    private function publishedTree(array $tree): array
    {
        $tree['chapters'] = array_values(
            array_filter(
                array_map(
                    function (array $chapter_group): ?array {
                        $chapter = $chapter_group['chapter'] ?? null;

                        if (! is_array($chapter) || ! $this->isPublishedNodeArray($chapter)) {
                            return null;
                        }

                        $chapter_group['sections'] = array_values(
                            array_filter(
                                array_map(
                                    function (array $section_group): ?array {
                                        $section = $section_group['section'] ?? null;

                                        if (! is_array($section) || ! $this->isPublishedNodeArray($section)) {
                                            return null;
                                        }

                                        $lessons = is_array($section_group['lessons'] ?? null)
                                            ? $section_group['lessons']
                                            : [];

                                        $section_group['lessons'] = array_values(
                                            array_filter(
                                                $lessons,
                                                fn (mixed $lesson): bool => is_array($lesson) && $this->isPublishedNodeArray($lesson)
                                            )
                                        );

                                        return $section_group;
                                    },
                                    is_array($chapter_group['sections'] ?? null) ? $chapter_group['sections'] : []
                                )
                            )
                        );

                        return $chapter_group;
                    },
                    is_array($tree['chapters'] ?? null) ? $tree['chapters'] : []
                )
            )
        );

        return $tree;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function isPublishedNodeArray(array $node): bool
    {
        return ContentStatus::PUBLISHED->value === (string) ($node['status'] ?? '');
    }

    private function assertPublishPermission(bool $required): void
    {
        if (! $required || $this->canPublishContent()) {
            return;
        }

        throw new ContentPermissionException(
            __('공개 상태를 변경하거나 공개 콘텐츠를 제거하려면 읽기자료 공개 권한이 필요합니다.', 'readcontents-library')
        );
    }
}
