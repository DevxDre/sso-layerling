<?php
declare(strict_types=1);

namespace Sso\Layerling;

/** Print jobs refer to a project in its owner's storage; no project content is copied. Callers check access. */
final class PrintQueue
{
    public const STATUSES = [
        'submitted' => 'Eingereicht, noch nicht geprüft',
        'approved' => 'Geprüft und freigegeben',
        'returned' => 'Zurückgegeben',
        'done' => 'Fertig',
    ];
    /** An approved job may name the printer it is currently printed on. */
    public const PRINTERS = ['A', 'B', 'C', 'D'];
    /** Actions of the supervision: allowed current statuses and the resulting status (null keeps it). */
    private const ACTIONS = [
        'approve' => [['submitted'], 'approved'],
        'release' => [['approved'], 'submitted'],
        'comment' => [['submitted', 'approved'], null],
        'printer' => [['approved'], null],
        'return' => [['submitted', 'approved'], 'returned'],
        'finish' => [['submitted', 'approved'], 'done'],
    ];
    public const COMMENT_MAX = 1000;
    private const RETENTION_SECONDS = 30 * 86400;
    private const MAX_OPEN_PER_OWNER = 10;
    private const MAX_JOBS = 1000;
    private const MAX_BYTES = 65536;
    private const MAX_FILES = 500;
    private const MAX_FOLDERS = 500;
    private const MAX_DEPTH = 12;
    private readonly string $root;
    private $lock;

    /** Requests that write a project hold the shared lock, so an approval never races with a save. */
    public function __construct(string $private, private readonly string $projects, private readonly bool $exclusive)
    {
        $this->root = $private . '/print-jobs';
        $lockPath = $this->root . '/.lock';
        if (!is_dir($this->root) || realpath($this->root) !== $this->root || is_link($lockPath)) {
            Gateway::fail(503, 'print_queue_unavailable');
        }
        $this->lock = fopen($lockPath, 'c+b');
        if (!$this->lock || !flock($this->lock, $exclusive ? LOCK_EX : LOCK_SH)) {
            Gateway::fail(503, 'print_queue_unavailable');
        }
    }

    public static function isAction(mixed $action): bool
    {
        return is_string($action) && isset(self::ACTIONS[$action]);
    }

    public static function isOpen(array $job): bool
    {
        return in_array($job['status'], ['submitted', 'approved'], true);
    }

    public static function label(array $job): string
    {
        return $job['printer'] === '' ? self::STATUSES[$job['status']] : 'Im Drucker ' . $job['printer'];
    }

    /** A view limited to one queued file uses this value in place of an owner ID. */
    public static function scope(array $job): string
    {
        return 'print-' . $job['id'];
    }

    public static function isScope(mixed $owner): bool
    {
        return is_string($owner) && preg_match('/^print-[a-f0-9]{32}$/D', $owner) === 1;
    }

    /** The queued file behind a limited view; the only access the supervision gets without rights for the account. */
    public static function view(string $private, SsoPolicy $policy, string $actor, string $scope): array
    {
        if (!$policy->supervisesPrintQueue($actor)) {
            Gateway::fail(403, 'access_denied');
        }
        $queue = new self($private, $private . '/projects', false);
        $job = $queue->get(substr($scope, 6));
        if (!self::isOpen($job)) {
            Gateway::fail(403, 'access_denied');
        }
        return $job + ['record' => $queue->record($job)];
    }

    /** All jobs that have not expired; the open ones come first, in the order set by the supervision. */
    public function jobs(): array
    {
        $jobs = [];
        foreach (new \DirectoryIterator($this->root) as $entry) {
            if (preg_match('/^([a-f0-9]{32})\.json$/D', $entry->getFilename(), $match) === 1) {
                $job = $this->read($match[1]);
                if ($job !== null) {
                    $jobs[] = $job;
                }
            }
        }
        $places = array_flip($this->order());
        $place = static fn(array $job): int => self::isOpen($job) ? $places[$job['id']] ?? PHP_INT_MAX - 1 : PHP_INT_MAX;
        usort($jobs, static fn(array $a, array $b): int => ($place($a) <=> $place($b))
            ?: ($a['created'] <=> $b['created']) ?: strcmp($a['id'], $b['id']));
        return $jobs;
    }

    public function get(mixed $id): array
    {
        $job = is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1 ? $this->read($id) : null;
        return $job ?? Gateway::fail(404, 'print_job_not_found');
    }

    private function read(string $id): ?array
    {
        $path = $this->root . '/' . $id . '.json';
        if (!is_file($path) && !is_link($path)) {
            return null;
        }
        // Jobs from before the printer field have none.
        $job = $this->json($path) + ['printer' => ''];
        $valid = isset(self::STATUSES[$job['status'] ?? '']) && in_array($job['printer'], ['', ...self::PRINTERS], true);
        foreach (['owner', 'submitter', 'path', 'fileName', 'comment', 'reviewed'] as $key) {
            $valid = $valid && is_string($job[$key] ?? null);
        }
        foreach (['version', 'created', 'statusAt'] as $key) {
            $valid = $valid && is_int($job[$key] ?? null);
        }
        if (!$valid || preg_match('/^[a-f0-9]{32}$/D', $job['owner']) !== 1) {
            Gateway::fail(503, 'print_queue_unavailable');
        }
        if (!self::isOpen($job) && $job['statusAt'] <= time() - self::RETENTION_SECONDS) {
            if ($this->exclusive && !unlink($path)) {
                Gateway::fail(503, 'print_queue_unavailable');
            }
            return null;
        }
        return ['id' => $id] + $job;
    }

    private function json(string $path): array
    {
        if (is_link($path) || filesize($path) > self::MAX_BYTES) {
            Gateway::fail(503, 'print_queue_unavailable');
        }
        $value = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        return is_array($value) ? $value : Gateway::fail(503, 'print_queue_unavailable');
    }

    /** @return list<string> job IDs; jobs that are not listed yet follow by submission time */
    private function order(): array
    {
        $path = $this->root . '/order.json';
        return is_file($path) || is_link($path) ? array_values(array_filter($this->json($path), is_string(...))) : [];
    }

    private function write(string $name, array $value): void
    {
        if (!$this->exclusive) {
            throw new \LogicException('Print queue update requires exclusive lock');
        }
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $tmp = tempnam($this->root, '.job-');
        try {
            if ($tmp === false || file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $this->root . '/' . $name)) {
                throw new \RuntimeException('Could not save print queue');
            }
        } finally {
            if ($tmp !== false && is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function save(array $job): void
    {
        $name = $job['id'] . '.json';
        unset($job['id']);
        $this->write($name, $job);
    }

    public function submit(string $actor, string $owner, array $form): string
    {
        $file = $this->file($owner, $form);
        $comment = self::comment($form);
        $jobs = $this->jobs();
        $open = array_filter($jobs, static fn(array $job): bool => $job['owner'] === $owner && self::isOpen($job));
        foreach ($open as $job) {
            if ($job['path'] === $file['path'] && $job['fileName'] === $file['fileName']) {
                Gateway::fail(409, 'print_already_queued');
            }
        }
        if (count($open) >= self::MAX_OPEN_PER_OWNER) {
            Gateway::fail(409, 'print_account_limit');
        }
        if (count($jobs) >= self::MAX_JOBS) {
            Gateway::fail(409, 'print_queue_full');
        }
        $now = time();
        $id = bin2hex(random_bytes(16));
        $this->save(['id' => $id, 'version' => 1, 'owner' => $owner, 'submitter' => $actor, ...$file,
            'comment' => $comment, 'status' => 'submitted', 'reviewed' => '', 'printer' => '', 'created' => $now, 'statusAt' => $now]);
        $this->write('order.json', [...array_column(array_filter($jobs, self::isOpen(...)), 'id'), $id]);
        return $id;
    }

    /** @return int the new version of the job */
    public function change(array $job, string $action, array $form): int
    {
        [$from, $status] = self::ACTIONS[$action];
        if (($form['version'] ?? null) !== (string) $job['version'] || !in_array($job['status'], $from, true)) {
            Gateway::fail(409, 'print_job_changed');
        }
        if ($action === 'comment') {
            $job['comment'] = self::comment($form);
        } elseif ($action === 'printer') {
            $printer = $form['printer'] ?? null;
            if (!in_array($printer, ['', ...self::PRINTERS], true)) {
                Gateway::fail(400, 'invalid_printer');
            }
            $job['printer'] = $printer;
        } elseif ($action === 'approve') {
            // The approval applies to the state shown on the page, not to a save in between.
            $revision = $this->revision($job);
            if ($revision === null || ($form['revision'] ?? null) !== $revision) {
                Gateway::fail(409, 'print_file_changed');
            }
            $job['reviewed'] = $revision;
        }
        if ($status !== null) {
            $job['status'] = $status;
            $job['statusAt'] = time();
            $job['printer'] = '';
            if ($status !== 'approved') {
                $job['reviewed'] = '';
            }
        }
        ++$job['version'];
        $this->save($job);
        return $job['version'];
    }

    /** Places a job in front of another open one, or at the end when $before is empty. */
    public function move(array $job, mixed $before): void
    {
        $ids = array_column(array_filter($this->jobs(), self::isOpen(...)), 'id');
        $others = array_values(array_diff($ids, [$job['id']]));
        $place = $before === '' ? count($others) : array_search($before, $others, true);
        if (count($others) === count($ids) || $place === false) {
            Gateway::fail(409, 'print_job_changed');
        }
        array_splice($others, $place, 0, [$job['id']]);
        $this->write('order.json', $others);
    }

    /**
     * Whether a request to the pinned store would change an approved file. Overwriting, deleting, moving and renaming a
     * project require its current revision in If-Match there, so the revision identifies the file however its name is
     * spelled. Equal contents saved within one second share a revision, so clearly different names are told apart.
     * Copies and exports leave the file unchanged.
     */
    public function blocks(string $owner, string $method, array $query, string $ifMatch, bool $maySave): bool
    {
        $set = static fn(string $key): bool => ($query[$key] ?? '') !== '';
        $saves = Operation::savesProject($method, $query);
        if ($method === 'GET' || ($method === 'POST' && ($set('folder') || $set('copyTo') || $set('exportFile')))
            || ($method === 'DELETE' && isset($query['exportFile'])) || ($saves && $maySave)) {
            return false;
        }
        $onFolder = isset($query['deleteFolder']) || $set('renameTo') || isset($query['moveFolderTo']);
        $revision = trim((string) preg_replace('~^W/~', '', trim($ifMatch)), '"');
        // The store ignores white space around folder names.
        $folder = static fn(string $path): string => implode('/', array_filter(array_map(
            static fn(string $part): string => (string) preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $part),
            explode('/', str_replace('\\', '/', $path))), static fn(string $part): bool => $part !== ''));
        foreach ($this->jobs() as $job) {
            if ($job['owner'] === $owner && $job['status'] === 'approved'
                && ($onFolder ? str_starts_with($folder($job['path']) . '/', $folder($query['path'] ?? '') . '/')
                    : $revision === $this->revision($job) && self::mayBeSameName($query['fileName'] ?? '', $job['fileName']))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Letters and digits survive every clean-up of names in the store; it may only shorten them. Other spellings
     * of a name, such as decomposed umlauts, are only told apart when both names are plain ASCII.
     */
    private static function mayBeSameName(string $requested, string $fileName): bool
    {
        if (preg_match('/[^\x20-\x7e]/', $requested . $fileName) === 1) {
            return true;
        }
        $key = static fn(string $name): string => (string) preg_replace('/[^a-z0-9]+/', '',
            strtolower(preg_replace('/\.(?:lyl|skf)$/i', '', basename($name))));
        [$a, $b] = [$key($requested), $key($fileName)];
        return str_starts_with($a, $b) || str_starts_with($b, $a);
    }

    public function isApproved(string $owner, string $path, string $fileName): bool
    {
        return array_any($this->jobs(), static fn(array $job): bool => $job['owner'] === $owner
            && $job['status'] === 'approved' && $job['path'] === $path && $job['fileName'] === $fileName);
    }

    /** Same formula as revision_for() in the pinned store; null when the project is no longer there. */
    public function revision(array $job): ?string
    {
        $stat = $this->stat($job);
        return $stat === null ? null : dechex($stat['size']) . '-' . dechex($stat['mtime'] * 1000000);
    }

    public function savedAt(array $job): ?int
    {
        return $this->stat($job)['mtime'] ?? null;
    }

    /** The file as the pinned store lists it, without revealing its folder. */
    private function record(array $job): ?array
    {
        $stat = $this->stat($job);
        return $stat === null ? null : ['fileName' => $job['fileName'], 'path' => '',
            'name' => preg_replace('/\.(?:lyl|skf)$/i', '', $job['fileName']), 'updatedAt' => $stat['mtime'] * 1000,
            'size' => $stat['size'], 'revision' => $this->revision($job)];
    }

    private function stat(array $job): ?array
    {
        $root = $this->projects . '/' . $job['owner'];
        $folder = $root . ($job['path'] === '' ? '' : '/' . $job['path']);
        $path = $folder . '/' . $job['fileName'];
        // realpath() also rejects linked folders inside the account.
        if (realpath($folder) !== $folder || is_link($path) || !is_file($path)) {
            return null;
        }
        clearstatcache(true, $path);
        $stat = @stat($path);
        return $stat === false ? null : $stat;
    }

    /** Projects of one account, newest first. @return array{files: list<array>, truncated: bool} */
    public function files(string $owner): array
    {
        $root = $this->projects . '/' . $owner;
        $files = [];
        $truncated = false;
        $folders = realpath($root) === $root && is_dir($root) ? [['', 0]] : [];
        for ($i = 0; $i < count($folders); ++$i) {
            [$folder, $depth] = $folders[$i];
            foreach (scandir($root . '/' . $folder) ?: [] as $name) {
                $path = ltrim($folder . '/' . $name, '/');
                $full = $root . '/' . $path;
                if ($name[0] === '.' || is_link($full) || !mb_check_encoding($name, 'UTF-8')) {
                    continue;
                }
                if (is_dir($full)) {
                    if ($depth >= self::MAX_DEPTH || count($folders) >= self::MAX_FOLDERS) {
                        $truncated = true;
                    } else {
                        $folders[] = [$path, $depth + 1];
                    }
                } elseif (preg_match('/\.(?:lyl|skf)$/iD', $name) === 1 && is_file($full)) {
                    $files[] = ['path' => $folder, 'fileName' => $name, 'savedAt' => (int) filemtime($full)];
                }
            }
        }
        usort($files, static fn(array $a, array $b): int => ($b['savedAt'] <=> $a['savedAt'])
            ?: strnatcasecmp($a['fileName'], $b['fileName']));
        return ['files' => array_slice($files, 0, self::MAX_FILES), 'truncated' => $truncated || count($files) > self::MAX_FILES];
    }

    private function file(string $owner, array $form): array
    {
        $path = $form['path'] ?? null;
        $name = $form['fileName'] ?? null;
        $valid = is_string($path) && is_string($name) && strlen($path) <= 2000 && strlen($name) <= 255
            && mb_check_encoding($path . $name, 'UTF-8') && preg_match('/\.(?:lyl|skf)$/iD', $name) === 1;
        foreach ($valid ? [...($path === '' ? [] : explode('/', $path)), $name] : [] as $part) {
            $valid = $valid && $part !== '' && $part[0] !== '.' && preg_match('~[\\\\/\x00-\x1f\x7f]~', $part) === 0;
        }
        if (!$valid) {
            Gateway::fail(400, 'invalid_print_file');
        }
        $file = ['path' => $path, 'fileName' => $name];
        if ($this->stat(['owner' => $owner] + $file) === null) {
            Gateway::fail(404, 'print_file_not_found');
        }
        return $file;
    }

    private static function comment(array $form): string
    {
        $value = $form['comment'] ?? null;
        if (!is_string($value) || strlen($value) > self::COMMENT_MAX * 5 || !mb_check_encoding($value, 'UTF-8')) {
            Gateway::fail(400, 'invalid_print_text');
        }
        // Forms submit CRLF, while maxlength counts a line break as one character.
        $value = trim(str_replace("\r\n", "\n", $value));
        if (mb_strlen($value) > self::COMMENT_MAX || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $value) === 1) {
            Gateway::fail(400, 'invalid_print_text');
        }
        return $value;
    }
}
