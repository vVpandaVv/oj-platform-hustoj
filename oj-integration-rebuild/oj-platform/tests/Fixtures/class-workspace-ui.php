<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity, ActionUrlProvider, HttpRequest, HttpResponse, RouteDefinition, RouteMatch};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{ActionAccessGuard, ActionResponse, CurrentAccount, CurrentAccountProvider, UserIdentity};
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassWorkspace;
use CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\WordPressClassRepository;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Action\SaveClassActionHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\{ClassHtml, ClassRequestFactory};
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Console\ClassManagementPageHandler;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Route\ClassCatalogPageHandler;
use CodingPanda\OjPlatform\Modules\JudgeDb\Application\JudgeResultCatalog;
use CodingPanda\OjPlatform\Modules\PlatformDb\Infrastructure\WordPress\WordPressApplicationDatabase;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use CodingPanda\OjPlatform\Shared\Selection\ChoiceProvider;
use CodingPanda\OjPlatform\Ui\Component\PaginationView;
use CodingPanda\OjPlatform\Ui\Icon\IconRenderer;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;

if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/Unit/d013-classes-scope.php';
$baseline = $d013Checks;
[$classes, $repository, $pdo] = $build(false, problemDirectory: $workspaceTestProblems ?? null);
$schema = (require dirname(__DIR__, 2) . '/config/classes-schema.php')[0];
$columns = array_column($schema['columns'], null, 'name');
d013Check($columns['workspace_sections']['nullable'] && $columns['workspace_revision']['default'] === 0, 'Existing rows need an empty layout.');
$pdo->exec('ALTER TABLE classes ADD COLUMN workspace_sections TEXT');
$pdo->exec('ALTER TABLE classes ADD COLUMN workspace_revision INTEGER NOT NULL DEFAULT 0');
$pdo->exec("INSERT INTO learning_groups (id,name,slug,description,visibility,owner_user_id,school_id) VALUES (103,'A2','a2','','private',3,10)");
$pdo->exec('INSERT INTO class_group_links(class_id,group_id,created_by_user_id) VALUES (205,103,3),(205,102,3)');
$pdo->exec("INSERT INTO class_problem_links(class_id,problem_id,sort_order,is_visible,available_from) VALUES"
    . "(205,301,0,1,NULL),(205,302,1,0,NULL),(205,303,2,1,'2099-12-01 00:00:00'),(205,304,3,1,NULL)");
$originalLinks = $pdo->query('SELECT * FROM class_problem_links')->fetchAll();

// wpdb::update implements IS NULL for null predicates (unlike the older generic SQLite fixture).
$wpdb = new class($pdo) {
    public function __construct(private PDO $pdo) {}
    public function update(string $table, array $data, array $where): int {
        $sets = implode(', ', array_map(fn ($k) => $k . ' = ?', array_keys($data)));
        $conditions = implode(' AND ', array_map(fn ($k) => $k . ' IS ?', array_keys($where)));
        $q = $this->pdo->prepare("UPDATE $table SET $sets WHERE $conditions");
        $q->execute([...array_values($data), ...array_values($where)]);
        return $q->rowCount();
    }
};
$store = new WordPressClassRepository(new WordPressApplicationDatabase($wpdb), new D013Clock());
$catalog = new class implements WorkspaceCatalog {
    public bool $on = true, $broken = false;
    public string $version = 'one';
    public array $queries = [], $overrides = [], $byProvider = [], $archived = [], $labels = ['studio' => '실습', 'other' => '도구 2'];
    public function providers(bool $teacher, bool $assessmentsOnly = false): array { return $this->on ? $this->labels : []; }
    public function query(string $provider, array $q, ?int &$sourceCount = null): array {
        $this->queries[] = $q;
        if ($this->broken) { throw new RuntimeException('unavailable'); }
        $rows = [];
        foreach (['r1'=>101,'r2'=>103,'foreign'=>102,'generic'=>0,'bad-url'=>0,'wrong-ref'=>0] as $ref => $group) {
            if (in_array($ref, $this->archived, true) && ($q['scope'] === 'choices' || ($q['view'] ?? '') === 'link_candidate')) { continue; }
            $rows[] = ($this->byProvider[$provider][$ref] ?? []) + ($this->overrides[$ref] ?? []) + ['ref'=>$ref,'group_id'=>$group,'title'=>'현재 '.$provider.' '.$ref,'kind'=>'실습',
                'url'=>$ref === 'bad-url' ? '//outside.invalid' : '/'.$this->version.'/'.$provider.'/'.$ref];
        }
        if ($q['scope'] === 'choices') {
            $rows[] = $rows[0];
            return array_slice($rows, $q['offset'], $q['limit']);
        }
        d013Check($q['scope'] === 'resolve' && $q['limit'] === 1, 'Use bounded, exact resolution.');
        return array_values(array_filter($rows, fn ($r) => $r['ref'] === ($q['ref'] === 'wrong-ref' ? 'generic' : $q['ref'])));
    }
};
$workspace = new ClassWorkspace($classes, $store, $catalog);
$ui = new class implements CurrentAccountProvider, ActionSecurity, ActionUrlProvider, PageResponder, ConsoleResponder,
    ActionAccessGuard, ActionResponse, ErrorReporter, ChoiceProvider {
    public int $user = 3;
    public string $redirectPath = '';
    public array $groupNames = [];
    public function current(): CurrentAccount { return new CurrentAccount(new UserIdentity($this->user, 'u'.$this->user, '', '사용자'), null); }
    public function hiddenFields(string $key): string { return '<input type="hidden" name="nonce" value="fixture">'; }
    public function verify(string $key, HttpRequest $r): bool { return $key === 'oj_class_save' && $r->bodyString('nonce') === 'fixture'; }
    public function verifyNonce(string $key, HttpRequest $r): void { if (!$this->verify($key,$r)) { throw new DomainException('nonce'); } }
    public function authenticatedActor(string $key,HttpRequest $r): UserIdentity { $this->verifyNonce($key,$r); return $this->current()->identity(); }
    public function actor(string $key,HttpRequest $r,string $capability): UserIdentity { return $this->authenticatedActor($key,$r); }
    public function throttle(string $scope,string $id,int $limit,int $windowSeconds): void {}
    public function actionUrl(): string { return '/action'; }
    public function ajaxUrl(): string { return '/ajax'; }
    public function guest(string $title,string $content,HttpRequest $r,int $status=200): HttpResponse { return HttpResponse::html($content,$status); }
    public function authenticated(string $title,string $content,HttpRequest $r,int $status=200): HttpResponse { return HttpResponse::html($content,$status); }
    public function respond(string $title,string $content,string $menu,HttpRequest $r,int $status=200): HttpResponse { return HttpResponse::html($content,$status); }
    public function redirect(string $path,UiMessage $message,int $userId=0): HttpResponse { $this->redirectPath=$path; return HttpResponse::html($message->code()); }
    public function report(Throwable $e): void { throw $e; }
    public function isAvailable(): bool { return true; }
    public function choicesFor(int $userId,array $includedIds=[]): array { return $this->groupNames; }
};
$html = new ClassHtml(new JudgeResultCatalog(), icons: new IconRenderer('/resources/ui/icons/lucide.svg'));
$edit = new ClassManagementPageHandler($ui,$ui,$classes,$ui,$ui,$html,$ui,new PaginationView(),workspace:$workspace);
$show = new ClassCatalogPageHandler($ui,$ui,$classes,$ui,$ui,$html,new PaginationView(),workspace:$workspace);
$post = new SaveClassActionHandler($classes,new ClassRequestFactory(new D013Users($logins)),$ui,$ui,$ui,$workspace);
$route = static fn ($key,$area,$id) => new RouteMatch(RouteDefinition::fromArray(['name'=>$key,'owner_module'=>'classes',
    'feature_key'=>'classes','path'=>'/classes','area'=>$area,'methods'=>['GET'],'authentication'=>'authenticated',
    'response_type'=>'html']), ['class_id'=>(string)$id]);
$editor = static fn ($params=[]) => $edit->handle($route('console.classes.edit','console',205),new HttpRequest('GET','/edit',
    ['workspace'=>'1'] + $params))->body();
$view = static function (int $actor, int $id=205, array $query=[]) use ($show,$route,$ui): string {
    $ui->user=$actor;
    return $show->handle($route('classes.show','public',$id),new HttpRequest('GET','/classes/'.$id,$query))->body();
};
