<?php
declare(strict_types=1);

namespace Sso\Layerling;

/** Local storage prototype. No login or identity issuer is exposed over HTTP. */
final class Gateway
{
    public const COOKIE = 'SSO_LAYERLING_SESSION';
    private readonly array $config;
    private readonly string $data;
    private Policy|SsoPolicy $policy;
    private readonly NativeSession $native;
    private readonly string $sources;
    private ?PrintQueue $printQueue = null;

    public function __construct(private readonly string $private, private readonly ?StorageConfig $storage = null)
    {
        umask(0077);
        // The legacy prototype remains loopback-only. StorageConfig is a separate validated SSO deployment.
        if ($storage === null && (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true))) {
            self::fail(503, 'local_prototype_only');
        }
        $storage?->assertRequest($private);
        $this->config = $storage?->values ?? json_decode((string) file_get_contents($private . '/config.json'), true, 32, JSON_THROW_ON_ERROR);
        $this->sources = $storage !== null ? $private . '/app' : $private;
        if (!in_array($this->config['authorizationModel'] ?? null, ['prototype-fresh-evidence', 'sso-last-login'], true)) {
            self::fail(503, 'invalid_configuration');
        }
        $origin = $this->config['origin'] ?? null;
        if ($storage === null && (!is_string($origin) || preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $origin) !== 1
            || ($this->config['mode'] ?? null) !== 'local-storage-prototype')) {
            self::fail(503, 'invalid_configuration');
        }
        if ($storage === null && ($_SERVER['HTTP_HOST'] ?? '') !== substr($origin, 7)) {
            self::fail(400, 'invalid_host');
        }
        foreach (['absoluteSeconds', 'idleSeconds'] as $key) {
            if (!is_int($this->config[$key] ?? null) || $this->config[$key] < 1) {
                self::fail(503, 'invalid_configuration');
            }
        }
        foreach (['projects', 'sessions'] as $directory) {
            $path = $private . '/' . $directory;
            if (is_link($path) || !is_dir($path) || !is_writable($path)) {
                self::fail(503, 'storage_unavailable');
            }
        }
        $this->data = $private . '/projects';
        $this->native = $storage?->session($private) ?? new NativeSession($private, 'sessions', self::COOKIE, false, $this->config['absoluteSeconds'], $this->config['idleSeconds']);
        $public = $storage !== null ? realpath($this->config['publicRoot']) : realpath($private . '/../public');
        $resolved = realpath($private);
        if ($resolved === false || $public === false || $resolved === $public
            || str_starts_with($resolved . '/', $public . '/')) {
            self::fail(503, 'invalid_layout');
        }
    }

    public static function fail(int $status, string $error): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $error], JSON_THROW_ON_ERROR), "\n";
        exit;
    }

    /** Authenticate without creating anonymous sessions or accepting URL IDs. */
    public function authenticate(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if (($origin !== null && $origin !== $this->config['origin'])
            || !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'none', ['none', 'same-origin'], true)) {
            self::fail(403, 'foreign_request');
        }
        if ($this->native->open() === null) {
            self::fail(401, 'authentication_required');
        }
        // Keep the native session lock until upstream exits. Logout therefore
        // waits for an admitted request; requests admitted after logout fail.
    }

    private function method(array $allowed, bool $touch = true): string
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, $allowed, true)) {
            header('Allow: ' . implode(', ', $allowed));
            self::fail(405, 'method_not_allowed');
        }
        $csrf = $_SERVER['HTTP_X_SSO_CSRF'] ?? null;
        if ($method === 'GET' && $csrf !== null && (!is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf))) {
            self::fail(403, 'csrf_rejected');
        }
        if ($method !== 'GET') {
            if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $this->config['origin']
                || !is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf)) {
                self::fail(403, 'csrf_rejected');
            }
        }
        if ($touch) { $_SESSION['lastSeen'] = time(); }
        return $method;
    }

    private function authorization(): Policy|SsoPolicy
    {
        return $this->config['authorizationModel'] === 'sso-last-login'
            ? new SsoPolicy($this->private, $this->config) : new Policy($this->private, $this->config);
    }

    public function session(): never
    {
        $this->authenticate();
        $method = $this->method($this->storage !== null ? ['GET'] : ['GET', 'POST']);
        if ($method === 'POST') {
            // The only POST operation here is logout. There is no login route.
            $this->destroySession();
            http_response_code(204);
            exit;
        }
        $this->policy = $this->authorization();
        $this->policy->requireActor($_SESSION['userId']);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['csrfToken' => $_SESSION['csrf']], JSON_THROW_ON_ERROR), "\n";
        exit;
    }

    /** Read-only editor probe: must not turn polling into user activity. */
    public function cadSession(): never
    {
        $this->authenticate();
        $this->method(['GET'], false);
        if ($this->storage === null) {
            self::fail(404, 'not_found');
        }
        $actor = $_SESSION['userId'];
        $policy = new SsoPolicy($this->private, $this->config);
        $selected = $_GET['owner'] ?? $actor;
        if (PrintQueue::isScope($selected)) {
            PrintQueue::view($this->private, $policy, $actor, $selected);
            $owner = ['userId' => $selected, 'canWrite' => false, 'canDelete' => false];
        } else {
            $owner = $policy->owner($actor, $selected);
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['userId'=>$actor, 'csrfToken'=>$_SESSION['csrf'],
            'ownerId'=>$owner['userId'], 'canWrite'=>$owner['canWrite'], 'canDelete'=>$owner['canDelete'],
            'expiresAt'=>min($_SESSION['issuedAt']+$this->config['absoluteSeconds'],
                $_SESSION['lastSeen']+$this->config['idleSeconds'])], JSON_THROW_ON_ERROR), "\n";
        exit;
    }

    public function templates(): never
    {
        if ($this->storage === null) {
            self::fail(404, 'not_found');
        }
        $this->authenticate();
        $method = $this->method(['GET', 'POST']);
        $actor = $_SESSION['userId'];
        $policy = new SsoPolicy($this->private, $this->config);
        $access = $policy->templateAccess($actor);
        if (!$access['teacher'] && !$access['student']) {
            self::fail(403, 'access_denied');
        }
        if ($method === 'POST') {
            if (!$access['teacher']) {
                self::fail(403, 'access_denied');
            }
            $catalog = new TemplateCatalog($this->private, true);
            if ($_GET === ['action' => 'publish']) {
                $catalog->publish($actor, $access['publishGroups'], $_POST, $_FILES['project'] ?? []);
                http_response_code(201);
            } elseif ($_GET === ['action' => 'withdraw']) {
                $entry = $catalog->get($_POST['id'] ?? null);
                if ($entry['publisher'] !== $actor) {
                    self::fail(404, 'template_not_found');
                }
                $catalog->withdraw($entry);
                http_response_code(204);
            } else {
                self::fail(400, 'invalid_operation');
            }
            exit;
        }

        $catalog = new TemplateCatalog($this->private, false);
        $canCopy = static fn(array $entry): bool => $access['student'] && array_intersect($access['groups'], $entry['groups']) !== [];
        if (array_keys($_GET) === ['id']) {
            $entry = $catalog->get($_GET['id']);
            if (!$canCopy($entry)) {
                self::fail(404, 'template_not_found');
            }
            header('Content-Type: application/vnd.layerling.project+zip');
            header('Content-Length: ' . $entry['bytes']);
            header('Content-Disposition: attachment; filename="vorlage.lyl"');
            readfile($entry['archive']);
            exit;
        }
        if ($_GET !== []) {
            self::fail(400, 'invalid_operation');
        }
        $entries = array_filter($catalog->entries(), static fn(array $entry): bool =>
            $canCopy($entry) || ($access['teacher'] && $entry['publisher'] === $actor));
        $csrf = $_SESSION['csrf'];
        $labels = $access['labels'] ?: ($_SESSION['diagnostic']['templateGroupLabels'] ?? []);
        $hasCad = is_file($this->sources . '/cad/index.html');
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'");
        // Same-origin JS POSTs need the configured Origin, not Origin:null.
        header('Referrer-Policy: same-origin');
        header('Content-Type: text/html; charset=utf-8');
        require __DIR__ . '/templates-page.php';
        exit;
    }

    public function printJobs(): never
    {
        if ($this->storage === null) {
            self::fail(404, 'not_found');
        }
        $this->authenticate();
        // The editor refreshes its overview by itself; like its session probe, that is no user activity.
        $overview = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $_GET === ['overview' => '1'];
        $method = $this->method(['GET', 'POST'], !$overview);
        $actor = $_SESSION['userId'];
        $policy = new SsoPolicy($this->private, $this->config);
        $accounts = array_column($policy->owners($actor), null, 'userId');
        if (!$policy->hasPrintQueue()) {
            self::fail(404, 'not_found');
        }
        $supervisor = $policy->supervisesPrintQueue($actor);
        // The supervision may queue every file it can read.
        $maySubmit = static fn(mixed $owner): bool => is_string($owner) && isset($accounts[$owner])
            && ($supervisor || $accounts[$owner]['canWrite'] === true);
        $isOwn = static fn(array $job): bool => $job['owner'] === $actor
            || ($job['submitter'] === $actor && isset($accounts[$job['owner']]));
        $queue = new PrintQueue($this->private, $this->data, !$overview);
        if ($overview) {
            $jobs = array_filter($queue->jobs(), static fn(array $job): bool => PrintQueue::isOpen($job) && ($supervisor || $isOwn($job)));
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['jobs' => array_values(array_map(static fn(array $job): array => ['id' => $job['id'],
                'fileName' => $job['fileName'], 'person' => $job['owner'] === $actor ? '' : $policy->title($job['owner']),
                'status' => $job['status'], 'printer' => $job['printer'], 'label' => PrintQueue::label($job)], $jobs))],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
            exit;
        }
        if ($method === 'POST') {
            $action = $_GET['action'] ?? null;
            if (array_keys($_GET) !== ['action'] || (!in_array($action, ['submit', 'move'], true) && !PrintQueue::isAction($action))) {
                self::fail(400, 'invalid_operation');
            }
            if ($action === 'submit') {
                $owner = $_POST['owner'] ?? null;
                if (!$maySubmit($owner)) {
                    self::fail(403, 'access_denied');
                }
            } elseif (!$supervisor) {
                self::fail(403, 'access_denied');
            } else {
                $job = $queue->get($_POST['id'] ?? null);
                $owner = $job['owner'];
            }
            if ($owner !== $actor) {
                Audit::begin($this->private, $actor, $owner, 'print-' . $action);
            }
            if ($action === 'move') {
                $queue->move($job, $_POST['before'] ?? null);
                http_response_code(204);
                exit;
            }
            $result = $action === 'submit' ? ['id' => $queue->submit($actor, $owner, $_POST)]
                : ['version' => $queue->change($job, $action, $_POST)];
            http_response_code($action === 'submit' ? 201 : 200);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
            exit;
        }
        if (array_keys($_GET) === ['files']) {
            $owner = $_GET['files'];
            if (!$maySubmit($owner)) {
                self::fail(403, 'access_denied');
            }
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($queue->files($owner), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
            exit;
        }
        if ($_GET !== []) {
            self::fail(400, 'invalid_operation');
        }
        $jobs = $queue->jobs();
        $queued = $supervisor ? array_filter($jobs, PrintQueue::isOpen(...)) : [];
        $own = array_filter($jobs, $isOwn);
        $csrf = $_SESSION['csrf'];
        $hasCad = is_file($this->sources . '/cad/index.html');
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'");
        // Same-origin JS POSTs need the configured Origin, not Origin:null.
        header('Referrer-Policy: same-origin');
        header('Content-Type: text/html; charset=utf-8');
        require __DIR__ . '/print-page.php';
        exit;
    }

    /** Serves only the queued file, as if it were the single project of a storage. */
    private function viewPrintJob(array $job, string $operation): void
    {
        $query = array_filter($_GET, static fn(string $value): bool => $value !== '');
        if ($operation !== 'read' || array_diff(array_keys($query), ['fileName', 'thumbnail', 'v']) !== []
            || ($query !== [] && ($query['fileName'] ?? null) !== $job['fileName'])) {
            self::fail(403, 'access_denied');
        }
        if ($query !== []) {
            $_GET = ['path' => $job['path']] + $query;
            return;
        }
        $projects = $job['record'] === null ? [] : [$job['record']];
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['enabled' => true, 'path' => '', 'total' => count($projects), 'folders' => [], 'allFolders' => [],
            'projects' => $projects], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
        exit;
    }

    /** An approved print job locks its file; the supervision may still save it where it may edit the account. */
    private function guardPrintJobs(string $actor, string $owner, string $method): void
    {
        $changes = $method !== 'GET' && ($_GET['settings'] ?? '') === '';
        $opens = $method === 'GET' && ($_GET['fileName'] ?? '') !== '' && !isset($_GET['thumbnail']);
        if ($this->storage === null || (!$changes && !$opens) || !$this->policy->hasPrintQueue()) {
            return;
        }
        $maySave = $this->policy->supervisesPrintQueue($actor);
        $queue = new PrintQueue($this->private, $this->data, false);
        if ($opens) {
            if (!$maySave && $queue->isApproved($owner, $_GET['path'] ?? '', $_GET['fileName'])) {
                header('X-SSO-Print-Locked: 1');
            }
            return;
        }
        if ($queue->blocks($owner, $method, $_GET, $_SERVER['HTTP_IF_MATCH'] ?? '', $maySave)) {
            self::fail(423, 'print_file_locked');
        }
        // Keep the shared lock until the store has finished writing.
        $this->printQueue = $queue;
    }

    private function destroySession(): void
    {
        $this->native->revoke();
    }

    /** Preserve owner scope in JSON thumbnail links without buffering downloads. */
    private function preserveThumbnailOwner(string $owner): void
    {
        ob_start(static function (string $body) use ($owner): string {
            try {
                $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($payload)) {
                    return $body;
                }
                $scope = static function (array &$record) use ($owner): void {
                    $url = $record['thumbnailUrl'] ?? null;
                    if (is_string($url) && str_starts_with($url, 'store.php?')) {
                        $record['thumbnailUrl'] = $url . '&_sso_owner=' . $owner;
                    }
                };
                if (is_array($payload['project'] ?? null)) {
                    $scope($payload['project']);
                }
                if (is_array($payload['projects'] ?? null)) {
                    foreach ($payload['projects'] as &$record) {
                        if (is_array($record)) {
                            $scope($record);
                        }
                    }
                    unset($record);
                }
                return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            } catch (\JsonException) {
                return $body;
            }
        });
    }

    public function owners(): never
    {
        if ($this->storage === null) { self::fail(404, 'not_found'); }
        $this->authenticate();
        $this->method(['GET']);
        $this->policy = $this->authorization();
        header('Content-Type: application/json; charset=utf-8');
        $owners = $this->policy->owners($_SESSION['userId'], $_GET === ['cad' => '1']);
        echo json_encode(['owners'=>$owners], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
        exit;
    }

    public function store(): never
    {
        $this->authenticate();
        $method = $this->method(['GET', 'POST', 'DELETE']);
        $actor = $_SESSION['userId'];
        $this->policy = $this->authorization();
        $this->policy->requireActor($actor);
        $owner = $_GET['_sso_owner'] ?? $actor;
        $job = null;
        if ($this->storage !== null && PrintQueue::isScope($owner)) {
            $job = PrintQueue::view($this->private, $this->policy, $actor, $owner);
            $owner = $job['owner'];
        }
        if (!is_string($owner) || preg_match('/^[a-f0-9]{32}$/D', $owner) !== 1) {
            self::fail(400, 'invalid_owner');
        }
        unset($_GET['_sso_owner']);
        $operation = Operation::classify($method, $_GET);
        if ($owner !== $actor) {
            Audit::begin($this->private, $actor, $owner, $job === null ? $operation : 'print-view');
        }
        if ($job === null) {
            $this->policy->authorize($actor, $owner, $operation);
            $this->guardPrintJobs($actor, $owner, $method);
        } else {
            $this->viewPrintJob($job, $operation);
        }
        $userRoot = $this->data . '/' . $owner;
        if (is_link($userRoot) || (!is_dir($userRoot) && !mkdir($userRoot, 0700))
            || realpath($userRoot) !== $userRoot || !is_writable($userRoot)) {
            self::fail(503, 'storage_unavailable');
        }
        $lock = json_decode((string) file_get_contents($this->sources . '/upstream.lock.json'), true, 16, JSON_THROW_ON_ERROR);
        $upstream = $this->sources . '/upstream/store.php';
        if (!is_string($lock['sha256'] ?? null) || is_link($upstream)
            || !hash_equals($lock['sha256'], hash_file('sha256', $upstream))) {
            self::fail(503, 'upstream_integrity_failed');
        }
        // Provide the resolved personal root, never a client identity header.
        // Explicitly overwrite all sources the pinned upstream script consults.
        // Upstream's own teacher and embedding roles stay off: only this gateway grants access.
        foreach (['LAYERLING_SHARED_PROJECTS_DIR' => $userRoot, 'LAYERLING_USER_HEADER' => '', 'LAYERLING_ALLOWED_ORIGINS' => '',
            'LAYERLING_TEACHERS' => '', 'LAYERLING_EMBED_HOST_ORIGINS' => ''] as $key => $value) {
            if (!putenv($key . '=' . $value)) {
                self::fail(503, 'storage_unavailable');
            }
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        unset($_SERVER['HTTP_X_FORWARDED_HOST'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        if ($method !== 'POST' && isset($_GET['exportFile'])) {
            ExportFiles::respond($userRoot, $method, $_GET);
        }
        if ($owner !== $actor && !($method === 'GET' && ($_GET['fileName'] ?? '') !== '')) {
            $this->preserveThumbnailOwner($owner);
        }
        if ($this->storage !== null && Operation::savesProject($method, $_GET)) {
            register_shutdown_function(function () use ($actor): void {
                if (in_array(http_response_code(), [200, 201], true)) {
                    ProjectActivity::record($this->private, $actor);
                }
            });
        }
        require $upstream;
        self::fail(503, 'upstream_did_not_respond');
    }
}
