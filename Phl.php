<?php

declare(strict_types=1);

/**
 * PHL 3.0 — Esnek, Sıfır Bağımlılıklı, Tek Dosyalık Modern PHP Şablon Motoru (.phl)
 *
 * Temel Felsefe:
 *   PHL geliştiricinin klasör düzenine karışmaz; app/, views/, pages/, layouts/,
 *   components/ gibi hiçbir klasörü zorunlu kılmaz. Tek klasör, çoklu klasör,
 *   @namespace veya doğrudan dosya yolu (Phl::file) ile çalışır.
 *
 * @version 3.0.0
 * @license MIT
 */

class PhlException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $templateFile = '',
        public readonly int $templateLine = 0,
        public readonly string $directive = '',
        public readonly string $expression = '',
        private readonly bool $debugMode = true,
        ?Throwable $previous = null,
    ) {
        parent::__construct($this->formatMessage($message), 0, $previous);
    }

    private function formatMessage(string $message): string
    {
        if (!$this->debugMode) {
            return 'PHL Template Error: Şablon işlenirken bir hata oluştu.';
        }

        $parts = ['PHL Template Error', ''];
        if ($this->templateFile !== '') {
            $parts[] = 'File: ' . $this->templateFile;
        }
        if ($this->templateLine > 0) {
            $parts[] = 'Line: ' . $this->templateLine;
        }
        if ($this->directive !== '') {
            $parts[] = 'Directive: ' . $this->directive;
        }
        if ($this->expression !== '') {
            $parts[] = 'Expression: ' . $this->expression;
        }
        $parts[] = '';
        $parts[] = 'Error: ' . $message;

        return implode("\n", $parts);
    }
}

final class PhlRaw
{
    public function __construct(public readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

final class Phl
{
    public const VERSION = '3.0.0';

    private static ?self $instance = null;

    /** @var list<string> */
    private array $paths = [];

    /** @var array<string, string> */
    private array $namespaces = [];

    /** @var array<string, callable> */
    private array $filters = [];

    /** @var array<string, mixed> */
    private array $globals = [];

    /** @var array<string, string> */
    private array $blocks = [];

    /** @var list<string> */
    private array $blockStack = [];

    private ?string $layout = null;

    /** @var array<string, string> */
    private array $styles = [];

    /** @var array<string, list<string>> */
    private array $stacks = [];

    /** @var list<string> */
    private array $pushStack = [];

    /** @var array<string, bool> */
    private array $onceKeys = [];

    /** @var list<string> */
    private array $compileDeps = [];

    private string $currentFile = '';
    private int $loopId = 0;

    /** @var list<array{id: int, hasEmpty: bool, type: string}> */
    private array $loopStack = [];

    /** @var list<string> */
    private array $safeFunctions = [
        'count',
        'empty',
        'isset',
        'in_array',
        'array_key_exists',
        'min',
        'max',
        'round',
        'floor',
        'ceil',
        'abs',
        'strlen',
        'mb_strlen',
        'str_contains',
        'str_starts_with',
        'str_ends_with',
        'date',
        'range',
        'is_array',
        'is_string',
        'is_numeric',
        'is_bool',
        'is_null',
        'hasSlot',
    ];

    private bool $safeMode = false;
    private bool $debug = true;
    private ?string $csrfToken = null;

    /**
     * @param string|list<string> $paths
     * @param string|false|null $cacheDir null => sys_get_temp_dir()/phl_cache, false => cache devre dışı
     */
    public function __construct(
        string|array $paths = [],
        private string|false|null $cacheDir = null,
        private bool $autoReload = true,
        bool $debug = true,
        bool $safeMode = false,
    ) {
        $this->debug = $debug;
        $this->safeMode = $safeMode;

        foreach ((array) $paths as $path) {
            $this->addPath($path);
        }

        $this->registerDefaultFilters();
        self::$instance = $this;
    }

    /**
     * @param string|list<string> $paths
     */
    public static function init(
        string|array $paths = [],
        string|false|null $cacheDir = null,
        bool $autoReload = true,
        bool $debug = true,
        bool $safeMode = false,
    ): self {
        return new self($paths, $cacheDir, $autoReload, $debug, $safeMode);
    }

    /**
     * Klasör veya namespace tanımlamadan doğrudan bir .phl dosyasını render eder.
     *
     * @param array<string, mixed> $data
     */
    public static function file(string $filePath, array $data = []): string
    {
        $real = realpath($filePath);
        if ($real === false || !is_file($real)) {
            $debug = self::$instance?->debug ?? true;
            throw new PhlException("Şablon dosyası bulunamadı: {$filePath}", $filePath, 0, '', '', $debug);
        }

        $engine = self::$instance ?? new self(dirname($real));
        return $engine->renderResolved($real, $data);
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            throw new PhlException('PHL henüz başlatılmadı. Phl::init() veya Phl::file() kullanın.');
        }
        return self::$instance;
    }

    public function addPath(string $dir, ?string $namespace = null): self
    {
        $clean = rtrim($dir, '/\\');
        $real = realpath($clean);
        $target = $real !== false ? $real : $clean;

        if ($namespace !== null) {
            $this->namespaces[ltrim($namespace, '@')] = $target;
        } elseif (!in_array($target, $this->paths, true)) {
            $this->paths[] = $target;
        }

        return $this;
    }

    public function setCacheDir(string|false|null $cacheDir): self
    {
        $this->cacheDir = $cacheDir;
        return $this;
    }

    public function setAutoReload(bool $autoReload): self
    {
        $this->autoReload = $autoReload;
        return $this;
    }

    public function setDebug(bool $debug): self
    {
        $this->debug = $debug;
        return $this;
    }

    public function setSafeMode(bool $safeMode): self
    {
        $this->safeMode = $safeMode;
        return $this;
    }

    public function setCsrfToken(string $token): self
    {
        $this->csrfToken = $token;
        return $this;
    }

    public function getCsrfToken(): string
    {
        if ($this->csrfToken !== null) {
            return $this->csrfToken;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['_phl_csrf'] ??= bin2hex(random_bytes(32));
            return (string) $_SESSION['_phl_csrf'];
        }
        $this->csrfToken = bin2hex(random_bytes(32));
        return $this->csrfToken;
    }

    public function allowFunction(string $fn): self
    {
        if (!in_array($fn, $this->safeFunctions, true)) {
            $this->safeFunctions[] = $fn;
        }
        return $this;
    }

    public function filter(string $name, callable $fn): self
    {
        $this->filters[$name] = $fn;
        return $this;
    }

    public function share(string $key, mixed $value): self
    {
        $this->globals[$key] = $value;
        return $this;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $view, array $data = []): string
    {
        $viewPath = $this->resolve($view);
        return $this->renderResolved($viewPath, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderResolved(string $viewPath, array $data = []): string
    {
        $savedState = [
            'blocks' => $this->blocks,
            'blockStack' => $this->blockStack,
            'layout' => $this->layout,
            'styles' => $this->styles,
            'stacks' => $this->stacks,
            'pushStack' => $this->pushStack,
            'onceKeys' => $this->onceKeys,
        ];

        $this->blocks = [];
        $this->blockStack = [];
        $this->layout = null;
        $this->styles = [];
        $this->stacks = [];
        $this->pushStack = [];
        $this->onceKeys = [];

        try {
            $ctx = array_merge($this->globals, $data);
            $output = $this->executeTemplate($viewPath, $ctx);

            // Nested layout zinciri desteği
            while ($this->layout !== null) {
                $nextLayout = $this->layout;
                $this->layout = null;
                $layoutPath = $this->resolve($nextLayout);
                $output = $this->executeTemplate($layoutPath, $ctx);
            }

            if (str_contains($output, '__PHL_STYLES_PLACEHOLDER__')) {
                $styleTag = $this->styles === []
                    ? ''
                    : "<style data-phl>\n" . implode("\n", $this->styles) . "\n</style>";
                $output = str_replace('__PHL_STYLES_PLACEHOLDER__', $styleTag, $output);
            }

            return $output;
        } finally {
            $this->blocks = $savedState['blocks'];
            $this->blockStack = $savedState['blockStack'];
            $this->layout = $savedState['layout'];
            $this->styles = $savedState['styles'];
            $this->stacks = $savedState['stacks'];
            $this->pushStack = $savedState['pushStack'];
            $this->onceKeys = $savedState['onceKeys'];
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renderPartial(string $view, array $data = [], array $parentCtx = []): string
    {
        $viewPath = $this->resolve($view);
        $ctx = array_merge($parentCtx, $data);
        return $this->executeTemplate($viewPath, $ctx);
    }

    /**
     * Component çözümlemede yalnızca kayıtlı path ve namespace'ler kullanılır.
     *
     * @param array<string, mixed> $props
     * @param array<string, string> $slots
     */
    public function component(string $name, array $props = [], array $slots = []): string
    {
        $path = $this->resolve($name);
        $savedLayout = $this->layout;
        $savedBlocks = $this->blocks;
        $savedBlockStack = $this->blockStack;

        $this->layout = null;
        $this->blocks = [];
        $this->blockStack = [];

        try {
            $ctx = array_merge($this->globals, $props, [
                'slots' => $slots,
                'slot' => $slots['default'] ?? '',
            ]);

            $output = $this->executeTemplate($path, $ctx);

            while ($this->layout !== null) {
                $nextLayout = $this->layout;
                $this->layout = null;
                $layoutPath = $this->resolve($nextLayout);
                $output = $this->executeTemplate($layoutPath, $ctx);
            }

            return $output;
        } finally {
            $this->layout = $savedLayout;
            $this->blocks = $savedBlocks;
            $this->blockStack = $savedBlockStack;
        }
    }

    public function clearCache(): int
    {
        $dir = $this->getCacheDir();
        if ($dir === null || !is_dir($dir)) {
            return 0;
        }

        $deleted = 0;
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
            if (is_file($file) && unlink($file)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /**
     * Güvenli nokta notasyonu erişimi (yalnızca dizi anahtarı ve public property; keyfi metot çağrısı engellidir).
     *
     * @param array<string, mixed> $ctx
     */
    public function get(array $ctx, string $path, mixed $default = null): mixed
    {
        $current = $ctx;
        foreach (explode('.', $path) as $seg) {
            if (is_array($current) && array_key_exists($seg, $current)) {
                $current = $current[$seg];
            } elseif (is_object($current)) {
                $vars = get_object_vars($current);
                if (array_key_exists($seg, $vars)) {
                    $current = $vars[$seg];
                } elseif (isset($current->$seg)) {
                    $current = $current->$seg;
                } else {
                    return $default;
                }
            } else {
                return $default;
            }
        }
        return $current;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    public function hasSlot(array $ctx, string $name = 'default'): bool
    {
        return trim((string) ($ctx['slots'][$name] ?? '')) !== '';
    }

    public function setLayout(string $layout): void
    {
        $this->layout = $layout;
    }

    public function startBlock(string $name): void
    {
        $this->blockStack[] = $name;
        ob_start();
    }

    public function endBlock(): void
    {
        $name = array_pop($this->blockStack);
        if ($name === null) {
            throw new PhlException('Eşleşmeyen @endblock direktifi.', $this->currentFile, 0, '@endblock', '', $this->debug);
        }

        $content = (string) ob_get_clean();
        if (isset($this->blocks[$name])) {
            $content = str_replace('__PHL_PARENT_BLOCK__', $content, $this->blocks[$name]);
        }
        $this->blocks[$name] = $content;
    }

    public function yieldBlock(string $name, string $default = ''): string
    {
        $val = $this->blocks[$name] ?? $default;
        return str_replace('__PHL_PARENT_BLOCK__', $default, $val);
    }

    public function startPush(string $name): void
    {
        $this->pushStack[] = $name;
        ob_start();
    }

    public function endPush(): void
    {
        $name = array_pop($this->pushStack);
        if ($name === null) {
            throw new PhlException('Eşleşmeyen @endpush direktifi.', $this->currentFile, 0, '@endpush', '', $this->debug);
        }
        $this->stacks[$name][] = (string) ob_get_clean();
    }

    public function renderStack(string $name): string
    {
        return implode("\n", $this->stacks[$name] ?? []);
    }

    public function checkOnce(string $key): bool
    {
        if (isset($this->onceKeys[$key])) {
            return false;
        }
        $this->onceKeys[$key] = true;
        return true;
    }

    public function addStyle(string $id, string $css): void
    {
        if ($css !== '' && !isset($this->styles[$id])) {
            $this->styles[$id] = $css;
        }
    }

    public function renderStyles(): string
    {
        return '__PHL_STYLES_PLACEHOLDER__';
    }

    public function renderDebug(mixed $value): string
    {
        if (!$this->debug) {
            return '';
        }
        ob_start();
        var_dump($value);
        $dump = htmlspecialchars((string) ob_get_clean(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return "<pre class=\"phl-debug\" style=\"background:#0f172a;color:#e2e8f0;padding:12px;border-radius:8px;overflow:auto;\">{$dump}</pre>";
    }

    public function validatePropType(string $name, mixed $value, string $type, string $file): void
    {
        $valid = match (strtolower($type)) {
            'int', 'integer' => is_int($value),
            'float', 'double' => is_float($value) || is_int($value),
            'string' => is_string($value),
            'bool', 'boolean' => is_bool($value),
            'array' => is_array($value),
            'object' => is_object($value),
            'callable' => is_callable($value),
            default => true,
        };

        if (!$valid) {
            throw new PhlException(
                "Prop '{$name}' için '{$type}' tipi bekleniyordu, " . get_debug_type($value) . ' verildi.',
                $file,
                0,
                '@props',
                $name,
                $this->debug
            );
        }
    }

    public function esc(mixed $value): string
    {
        if ($value instanceof PhlRaw) {
            return $value->value;
        }
        if ($value === null || $value === false) {
            return '';
        }
        if ($value === true) {
            return '1';
        }
        if (is_array($value) || (is_object($value) && !method_exists($value, '__toString'))) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function applyFilter(string $name, mixed $value, mixed ...$args): mixed
    {
        if (!isset($this->filters[$name])) {
            throw new PhlException("Tanımsız filtre: '{$name}'.", $this->currentFile, 0, 'filter', $name, $this->debug);
        }
        return ($this->filters[$name])($value, ...$args);
    }

    private function getCacheDir(): ?string
    {
        if ($this->cacheDir === false) {
            return null;
        }
        return $this->cacheDir ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phl_cache');
    }

    /**
     * Path traversal korumalı şablon çözümleyici.
     */
    private function resolve(string $view): string
    {
        $view = trim($view);
        if ($view === '') {
            throw new PhlException('Boş şablon adı verilemez.', '', 0, '', '', $this->debug);
        }

        // @namespace/yol desteği
        if (str_starts_with($view, '@')) {
            if (!preg_match('/^@([a-zA-Z0-9_-]+)[\/\\\\](.+)$/', $view, $m)) {
                throw new PhlException("Geçersiz namespace formatı: '{$view}'.", '', 0, '', $view, $this->debug);
            }
            $ns = $m[1];
            if (!isset($this->namespaces[$ns])) {
                throw new PhlException("Tanımsız namespace: '@{$ns}'.", '', 0, '', $view, $this->debug);
            }
            $base = $this->namespaces[$ns];
            $rel = $this->normalizeRelSafe($m[2], $view);
            $candidate = $base . DIRECTORY_SEPARATOR . $rel;
            $real = $this->verifyWithinBase($candidate, $base, $view);
            if ($real !== null) {
                return $real;
            }
            throw new PhlException("Şablon bulunamadı: '{$view}'.", $candidate, 0, '', $view, $this->debug);
        }

        // Mutlak dosya yolu (sadece Phl::file veya doğrudan tam yol verildiyse ve kayıtlı path içindeyse veya .phl ise)
        if ($this->isAbsolutePath($view)) {
            $real = realpath($view);
            if ($real !== false && is_file($real)) {
                return $real;
            }
            throw new PhlException("Şablon dosyası bulunamadı: '{$view}'.", $view, 0, '', $view, $this->debug);
        }

        // Kayıtlı tüm klasörlerde ara (nokta veya slash ile alt klasör desteği)
        $rel = $this->normalizeRelSafe($view, $view);
        foreach ($this->paths as $base) {
            $candidate = $base . DIRECTORY_SEPARATOR . $rel;
            $real = $this->verifyWithinBase($candidate, $base, $view);
            if ($real !== null) {
                return $real;
            }
        }

        throw new PhlException("'{$view}' şablonu kayıtlı yolların hiçbirinde bulunamadı.", '', 0, '', $view, $this->debug);
    }

    private function normalizeRelSafe(string $subpath, string $originalView): string
    {
        $clean = str_replace('\\', '/', trim($subpath));
        if (str_contains($clean, "\0")) {
            throw new PhlException('Geçersiz null byte içeren şablon yolu.', '', 0, '', $originalView, $this->debug);
        }

        if (str_ends_with($clean, '.phl')) {
            $clean = substr($clean, 0, -4);
        }

        $segments = preg_split('/[\/.]+/', trim($clean, '/')) ?: [];
        foreach ($segments as $seg) {
            if ($seg === '..' || $seg === '') {
                throw new PhlException("Güvenlik ihlali: Geçersiz yol parçası ('{$originalView}').", '', 0, '', $originalView, $this->debug);
            }
        }

        return implode(DIRECTORY_SEPARATOR, $segments) . '.phl';
    }

    private function verifyWithinBase(string $candidate, string $base, string $originalView): ?string
    {
        $realBase = realpath($base);
        $realCandidate = realpath($candidate);
        if ($realBase === false || $realCandidate === false || !is_file($realCandidate)) {
            return null;
        }

        $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($realCandidate, $prefix)) {
            throw new PhlException("Güvenlik ihlali: Path traversal engellendi ('{$originalView}').", '', 0, '', $originalView, $this->debug);
        }

        return $realCandidate;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || (strlen($path) >= 3 && ctype_alpha($path[0]) && $path[1] === ':' && ($path[2] === '\\' || $path[2] === '/'));
    }

    /**
     * @param array<string, mixed> $__ctx
     */
    private function executeTemplate(string $viewPath, array $__ctx): string
    {
        $prevFile = $this->currentFile;
        $this->currentFile = $viewPath;
        $__phl = $this;

        try {
            $cacheDir = $this->getCacheDir();

            if ($cacheDir === null) {
                $compiled = $this->compileWithDeps($viewPath);
                ob_start();
                try {
                    eval('?>' . $compiled['code']);
                } catch (Throwable $e) {
                    ob_end_clean();
                    throw $e;
                }
                return (string) ob_get_clean();
            }

            $compiledPath = $this->compileIfNeeded($viewPath, $cacheDir);
            ob_start();
            try {
                include $compiledPath;
            } catch (Throwable $e) {
                ob_end_clean();
                throw $e;
            }
            return (string) ob_get_clean();
        } catch (PhlException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new PhlException($e->getMessage(), $viewPath, $e->getLine(), '', '', $this->debug, $e);
        } finally {
            $this->currentFile = $prevFile;
        }
    }

    private function compileIfNeeded(string $viewPath, string $cacheDir): string
    {
        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            throw new PhlException("Önbellek klasörü oluşturulamadı: {$cacheDir}", $viewPath, 0, '', '', $this->debug);
        }

        $key = hash('sha256', self::VERSION . '|' . PHP_VERSION_ID . '|' . ($this->safeMode ? '1' : '0') . '|' . $viewPath);
        $compiledPath = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . $key . '.php';

        $needsCompile = !is_file($compiledPath);
        if (!$needsCompile && $this->autoReload) {
            $cacheMtime = filemtime($compiledPath);
            if ($cacheMtime < filemtime($viewPath)) {
                $needsCompile = true;
            } else {
                $meta = $this->readCacheMetadata($compiledPath);
                if ($meta === null || ($meta['version'] ?? '') !== self::VERSION || ($meta['php'] ?? 0) !== PHP_VERSION_ID) {
                    $needsCompile = true;
                } else {
                    foreach ($meta['deps'] ?? [] as $depFile) {
                        if (!is_file($depFile) || filemtime($depFile) > $cacheMtime) {
                            $needsCompile = true;
                            break;
                        }
                    }
                }
            }
        }

        if ($needsCompile) {
            $result = $this->compileWithDeps($viewPath);
            $metaJson = json_encode([
                'version' => self::VERSION,
                'php' => PHP_VERSION_ID,
                'deps' => $result['deps'],
            ], JSON_UNESCAPED_SLASHES);

            $payload = "<?php /*PHL_META:{$metaJson}*/ ?>\n" . $result['code'];
            $tmpFile = $compiledPath . '.tmp.' . bin2hex(random_bytes(6));
            file_put_contents($tmpFile, $payload, LOCK_EX);
            rename($tmpFile, $compiledPath);
        }

        return $compiledPath;
    }

    /**
     * @return array{version?: string, php?: int, deps?: list<string>}|null
     */
    private function readCacheMetadata(string $compiledPath): ?array
    {
        $fh = fopen($compiledPath, 'rb');
        if ($fh === false) {
            return null;
        }
        $firstLine = fgets($fh, 16384);
        fclose($fh);

        if ($firstLine === false || !preg_match('/^<\?php \/\*PHL_META:(.*?)\*\/ \?>/', $firstLine, $m)) {
            return null;
        }

        $decoded = json_decode($m[1], true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{code: string, deps: list<string>}
     */
    private function compileWithDeps(string $viewPath): array
    {
        $prevDeps = $this->compileDeps;
        $this->compileDeps = [];

        try {
            $source = (string) file_get_contents($viewPath);
            $code = $this->compile($source, $viewPath);
            return [
                'code' => $code,
                'deps' => array_values(array_unique($this->compileDeps)),
            ];
        } finally {
            $this->compileDeps = $prevDeps;
        }
    }

    private function recordDep(string $viewName): void
    {
        try {
            $resolved = $this->resolve($viewName);
            $this->compileDeps[] = $resolved;
        } catch (Throwable) {
            // Dinamik ifade veya çalışma zamanında çözülecek yol olabilir
        }
    }

    private function compile(string $src, string $path): string
    {
        $this->loopId = 0;
        $this->loopStack = [];
        $src = str_replace(["\r\n", "\r"], "\n", $src);

        // @{{ }} ve @php ... @endphp koruması
        $saved = [];
        $src = (string) preg_replace_callback('/@(\{\{.*?\}\})/s', function (array $m) use (&$saved): string {
            $k = '__PHL_RAW_' . count($saved) . '__';
            $saved[$k] = $m[1];
            return $k;
        }, $src);

        $src = (string) preg_replace_callback('/@php\b(.*?)@endphp\b/s', function (array $m, int $offset = 0) use (&$saved, $src, $path): string {
            if ($this->safeMode) {
                throw new PhlException(
                    'Güvenli modda (safeMode) @php direktifi kullanılamaz.',
                    $path,
                    $this->lineAt($src, $m[0], $offset),
                    '@php',
                    '',
                    $this->debug
                );
            }
            $k = '__PHL_RAW_' . count($saved) . '__';
            $saved[$k] = "<?php\n" . trim($m[1]) . "\n?>";
            return $k;
        }, $src);

        // Yorumlar {# ... #}
        $src = (string) preg_replace('/\{#.*?#\}/s', '', $src);

        // <style scoped> blokları (CSS token ayrıştırıcılı)
        $src = $this->compileScopedStyles($src, $path);

        // <slot /> ve <slot name="..." /> (fallback içeriği @if/{{ }} destekler)
        $src = (string) preg_replace('/<slot\s*\/>/i', "<?php echo \$__ctx['slot'] ?? ''; ?>", $src);
        $src = (string) preg_replace_callback(
            '/<slot\s+name=["\']([a-zA-Z0-9_-]+)["\']\s*(?:\/>|>(.*?)<\/slot>)/is',
            function (array $m): string {
                $slotKey = var_export($m[1], true);
                $fallback = $m[2] ?? '';
                if ($fallback === '') {
                    return "<?php echo \$__ctx['slots'][{$slotKey}] ?? ''; ?>";
                }
                return "<?php if ((\$__ctx['slots'][{$slotKey}] ?? '') !== ''): echo \$__ctx['slots'][{$slotKey}]; else: ?>{$fallback}<?php endif; ?>";
            },
            $src
        );

        // <phl:bilesen> ve <phl:@ns/bilesen> taraması (dengeli tırnak destekli)
        $src = $this->compileComponentTags($src, $path);

        // Tek kelimelik direktifler
        $src = (string) preg_replace('/@phlStyles\b/', '<?php echo $__phl->renderStyles(); ?>', $src);
        $src = (string) preg_replace('/@csrf\b/', '<?php echo \'<input type="hidden" name="_token" value="\' . $__phl->esc($__phl->getCsrfToken()) . \'">\'; ?>', $src);
        $src = (string) preg_replace('/@parent\b/', '__PHL_PARENT_BLOCK__', $src);

        // @once ... @endonce
        $onceCounter = 0;
        $src = (string) preg_replace_callback('/@once\b(.*?)@endonce\b/s', function (array $m) use (&$onceCounter, $path): string {
            $key = var_export(hash('sha256', $path . ':' . (++$onceCounter)), true);
            return "<?php if (\$__phl->checkOnce({$key})): ?>{$m[1]}<?php endif; ?>";
        }, $src);

        // Yerleşim & veri direktifleri
        $src = $this->directive($src, $path, 'props', fn (string $a): string => $this->compilePropsDirective($a, $path));
        $src = $this->directive($src, $path, 'extends', function (string $a) use ($path): string {
            if (preg_match('/^[\'"]([^\'"]+)[\'"]$/', $a, $m)) {
                $this->recordDep($m[1]);
            }
            return "<?php \$__phl->setLayout({$this->compileExpr($a, $path, '@extends')}); ?>";
        });
        $src = $this->directive($src, $path, 'block', fn (string $a): string => "<?php \$__phl->startBlock({$this->compileExpr($a, $path, '@block')}); ?>");
        $src = (string) preg_replace('/@endblock\b/', '<?php $__phl->endBlock(); ?>', $src);
        $src = $this->directive($src, $path, 'yield', fn (string $a): string => "<?php echo \$__phl->yieldBlock({$this->compileExpr($a, $path, '@yield')}); ?>");
        $src = $this->directive($src, $path, 'push', fn (string $a): string => "<?php \$__phl->startPush({$this->compileExpr($a, $path, '@push')}); ?>");
        $src = (string) preg_replace('/@endpush\b/', '<?php $__phl->endPush(); ?>', $src);
        $src = $this->directive($src, $path, 'stack', fn (string $a): string => "<?php echo \$__phl->renderStack({$this->compileExpr($a, $path, '@stack')}); ?>");
        $src = $this->directive($src, $path, 'debug', fn (string $a): string => "<?php echo \$__phl->renderDebug({$this->compileExpr($a, $path, '@debug')}); ?>");
        $src = $this->directive($src, $path, 'include', function (string $a) use ($path): string {
            if (preg_match('/^[\'"]([^\'"]+)[\'"]\s*(?:,\s*(.+))?$/s', $a, $m)) {
                $this->recordDep($m[1]);
                $tpl = var_export($m[1], true);
                $dataExpr = isset($m[2]) ? $this->compileExpr(trim($m[2]), $path, '@include') : '[]';
                return "<?php echo \$__phl->renderPartial({$tpl}, {$dataExpr}, \$__ctx); ?>";
            }
            return "<?php echo \$__phl->renderPartial({$this->compileExpr($a, $path, '@include')}, [], \$__ctx); ?>";
        });

        // Kontrol direktifleri
        $src = $this->directive($src, $path, 'if', fn (string $a): string => "<?php if ({$this->compileExpr($a, $path, '@if')}): ?>");
        $src = $this->directive($src, $path, 'elseif', fn (string $a): string => "<?php elseif ({$this->compileExpr($a, $path, '@elseif')}): ?>");
        $src = (string) preg_replace('/@else\b/', '<?php else: ?>', $src);
        $src = (string) preg_replace('/@endif\b/', '<?php endif; ?>', $src);

        $src = $this->directive($src, $path, 'unless', fn (string $a): string => "<?php if (!({$this->compileExpr($a, $path, '@unless')})): ?>");
        $src = (string) preg_replace('/@endunless\b/', '<?php endif; ?>', $src);

        $src = $this->directive($src, $path, 'isset', fn (string $a): string => "<?php if (({$this->compileExpr($a, $path, '@isset')}) !== null): ?>");
        $src = (string) preg_replace('/@endisset\b/', '<?php endif; ?>', $src);

        // @empty($expr) ... @endempty (standalone)
        $src = $this->directive($src, $path, 'empty', fn (string $a): string => "<?php if (empty({$this->compileExpr($a, $path, '@empty')})): ?>");
        $src = (string) preg_replace('/@endempty\b/', '<?php endif; ?>', $src);

        // @switch / @case / @default / @endswitch
        $src = $this->directive($src, $path, 'switch', fn (string $a): string => "<?php switch ({$this->compileExpr($a, $path, '@switch')}): ?>");
        $src = $this->directive($src, $path, 'case', fn (string $a): string => "<?php case {$this->compileExpr($a, $path, '@case')}: ?>");
        $src = (string) preg_replace('/@default\b/', '<?php default: ?>', $src);
        $src = (string) preg_replace('/@endswitch\b/', '<?php endswitch; ?>', $src);

        // @break(cond) / @break / @continue(cond) / @continue
        $src = $this->directive($src, $path, 'break', fn (string $a): string => $a !== '' ? "<?php if ({$this->compileExpr($a, $path, '@break')}): break; endif; ?>" : '<?php break; ?>');
        $src = (string) preg_replace('/@break\b/', '<?php break; ?>', $src);
        $src = $this->directive($src, $path, 'continue', fn (string $a): string => $a !== '' ? "<?php if ({$this->compileExpr($a, $path, '@continue')}): continue; endif; ?>" : '<?php continue; ?>');
        $src = (string) preg_replace('/@continue\b/', '<?php continue; ?>', $src);

        // @for / @forelse / @empty / @endfor / @endforelse
        $src = $this->compileLoops($src, $path);

        // Çıktılar: {!! raw !!} ve {{ escaped|filtre }}
        $src = (string) preg_replace_callback('/\{!!\s*(.+?)\s*!!\}/s', fn (array $m): string => "<?php echo {$this->pipeExpr($m[1], true, $path)}; ?>", $src);
        $src = (string) preg_replace_callback('/\{\{\s*(.+?)\s*\}\}/s', fn (array $m): string => "<?php echo {$this->pipeExpr($m[1], false, $path)}; ?>", $src);

        return $saved === [] ? $src : strtr($src, $saved);
    }

    private function compileLoops(string $src, string $path): string
    {
        $pattern = '/@(forelse|for|empty|endforelse|endfor)\b/';
        $offset = 0;

        while (preg_match($pattern, $src, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $tag = $m[1][0];
            $pos = $m[0][1];

            if ($tag === 'for' || $tag === 'forelse') {
                // Parantezli argümanı çıkar
                $afterPos = $pos + strlen($m[0][0]);
                $len = strlen($src);
                $j = $afterPos;
                while ($j < $len && ($src[$j] === ' ' || $src[$j] === "\t")) {
                    $j++;
                }
                if ($j >= $len || $src[$j] !== '(') {
                    $offset = $afterPos;
                    continue;
                }
                [$args, $endPos] = $this->extractBalancedParens($src, $j, $path, '@' . $tag);
                $rep = $this->buildLoopStart($args, $tag, $path, $this->lineNumberAt($src, $pos));
                $src = substr_replace($src, $rep, $pos, $endPos - $pos);
                $offset = $pos + strlen($rep);
            } elseif ($tag === 'empty') {
                // Parantezli @empty($x) ise standalone kalır (zaten üstte işlendi, ama sıraya karşı kontrol)
                $afterPos = $pos + strlen($m[0][0]);
                if ($afterPos < strlen($src) && $src[$afterPos] === '(') {
                    $offset = $afterPos;
                    continue;
                }
                $topIdx = count($this->loopStack) - 1;
                if ($topIdx < 0) {
                    throw new PhlException('@empty direktifi yalnızca @for veya @forelse içinde kullanılabilir.', $path, $this->lineNumberAt($src, $pos), '@empty', '', $this->debug);
                }
                $this->loopStack[$topIdx]['hasEmpty'] = true;
                $id = $this->loopStack[$topIdx]['id'];
                $rep = "<?php endforeach; if (\$__e{$id}): ?>";
                $src = substr_replace($src, $rep, $pos, strlen($m[0][0]));
                $offset = $pos + strlen($rep);
            } else {
                // endfor veya endforelse
                $expectedType = $tag === 'endforelse' ? 'forelse' : 'for';
                $top = array_pop($this->loopStack);
                if ($top === null || $top['type'] !== $expectedType) {
                    throw new PhlException(
                        "Beklenmeyen kapanış direktifi: @{$tag}.",
                        $path,
                        $this->lineNumberAt($src, $pos),
                        '@' . $tag,
                        '',
                        $this->debug
                    );
                }
                $id = $top['id'];
                $rep = ($top['hasEmpty'] ? '<?php endif; ' : '<?php endforeach; ') . "\$__ctx = \$__prevCtx{$id}; ?>";
                $src = substr_replace($src, $rep, $pos, strlen($m[0][0]));
                $offset = $pos + strlen($rep);
            }
        }

        if ($this->loopStack !== []) {
            $unclosed = array_pop($this->loopStack);
            throw new PhlException("Kapatılmamış @{$unclosed['type']} döngüsü.", $path, 0, '@' . $unclosed['type'], '', $this->debug);
        }

        return $src;
    }

    private function buildLoopStart(string $args, string $type, string $path, int $line): string
    {
        if (!preg_match('/^(?:([a-zA-Z_][a-zA-Z0-9_]*)\s*,\s*)?([a-zA-Z_][a-zA-Z0-9_]*)\s+in\s+(.+)$/s', trim($args), $m)) {
            throw new PhlException("Geçersiz @{$type} sözdizimi.", $path, $line, '@' . $type, $args, $this->debug);
        }

        $id = ++$this->loopId;
        $this->loopStack[] = ['id' => $id, 'hasEmpty' => false, 'type' => $type];

        $keyVar = $m[1] !== '' ? var_export($m[1], true) : null;
        $valVar = var_export($m[2], true);
        $listExpr = $this->compileExpr(trim($m[3]), $path, '@' . $type);

        $php = "<?php \$__prevCtx{$id} = \$__ctx; \$__list{$id} = ({$listExpr}) ?? []; \$__cnt{$id} = is_countable(\$__list{$id}) ? count(\$__list{$id}) : 0; \$__idx{$id} = 0; \$__e{$id} = true; ";
        $php .= "foreach (\$__list{$id} as \$__k{$id} => \$__v{$id}): \$__e{$id} = false; ";
        if ($keyVar !== null) {
            $php .= "\$__ctx[{$keyVar}] = \$__k{$id}; ";
        }
        $php .= "\$__ctx[{$valVar}] = \$__v{$id}; ";
        $php .= "\$__ctx['loop'] = ['index' => \$__idx{$id} + 1, 'index0' => \$__idx{$id}, 'first' => \$__idx{$id} === 0, 'last' => \$__idx{$id} === \$__cnt{$id} - 1, 'count' => \$__cnt{$id}]; \$__idx{$id}++; ?>";

        return $php;
    }

    private function compilePropsDirective(string $args, string $path): string
    {
        $compiledArgs = $this->compileExpr($args, $path, '@props');
        $fileExport = var_export($path, true);
        return "<?php \$__rawProps = {$compiledArgs}; foreach (\$__rawProps as \$__pk => \$__pd) { "
            . "\$__spec = is_int(\$__pk) ? \$__pd : \$__pk; "
            . "\$__parts = explode(':', (string) \$__spec, 2); "
            . "\$__pName = \$__parts[0]; \$__pType = \$__parts[1] ?? null; "
            . "if (is_int(\$__pk)) { if (!array_key_exists(\$__pName, \$__ctx)) { throw new \\PhlException(\"Zorunlu prop eksik: '{\$__pName}'\", {$fileExport}, 0, '@props', \$__pName); } } "
            . "elseif (!array_key_exists(\$__pName, \$__ctx)) { \$__ctx[\$__pName] = \$__pd; } "
            . "if (\$__pType !== null) { \$__phl->validatePropType(\$__pName, \$__ctx[\$__pName], \$__pType, {$fileExport}); } "
            . "} unset(\$__rawProps); ?>";
    }

    private function compileComponentTags(string $src, string $path): string
    {
        $offset = 0;
        while (preg_match('/<phl:(@?[a-zA-Z0-9_.\-\/]+)/', $src, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $startPos = $m[0][1];
            $name = $m[1][0];
            $afterNamePos = $startPos + strlen($m[0][0]);

            if ($name === 'slot') {
                $offset = $afterNamePos;
                continue;
            }

            [$attrStr, $tagEndPos, $isSelfClosing] = $this->scanOpenTagEnd($src, $afterNamePos, $path, $name);

            if ($isSelfClosing) {
                $rep = $this->buildComponentPhp($name, $attrStr, '', $path);
                $src = substr_replace($src, $rep, $startPos, $tagEndPos - $startPos);
                $offset = $startPos + strlen($rep);
                continue;
            }

            $closeTag = "</phl:{$name}>";
            $closePos = $this->findMatchingCloseTag($src, $tagEndPos, $name, $path);
            $inner = substr($src, $tagEndPos, $closePos - $tagEndPos);

            // İç içe bileşenleri özyinelemeli derle
            $inner = $this->compileComponentTags($inner, $path);
            $rep = $this->buildComponentPhp($name, $attrStr, $inner, $path);

            $totalEnd = $closePos + strlen($closeTag);
            $src = substr_replace($src, $rep, $startPos, $totalEnd - $startPos);
            $offset = $startPos + strlen($rep);
        }

        return $src;
    }

    /**
     * @return array{0: string, 1: int, 2: bool}
     */
    private function scanOpenTagEnd(string $src, int $pos, string $path, string $name): array
    {
        $len = strlen($src);
        $sq = false;
        $dq = false;
        $i = $pos;

        while ($i < $len) {
            $ch = $src[$i];
            $prev = $i > 0 ? $src[$i - 1] : '';

            if ($ch === "'" && !$dq && $prev !== '\\') {
                $sq = !$sq;
            } elseif ($ch === '"' && !$sq && $prev !== '\\') {
                $dq = !$dq;
            } elseif (!$sq && !$dq) {
                if ($ch === '/' && $i + 1 < $len && $src[$i + 1] === '>') {
                    return [substr($src, $pos, $i - $pos), $i + 2, true];
                }
                if ($ch === '>') {
                    return [substr($src, $pos, $i - $pos), $i + 1, false];
                }
            }
            $i++;
        }

        throw new PhlException("Kapanmamış <phl:{$name}> etiketi.", $path, $this->lineNumberAt($src, $pos), "<phl:{$name}>", '', $this->debug);
    }

    private function findMatchingCloseTag(string $src, int $startPos, string $name, string $path): int
    {
        $depth = 1;
        $pos = $startPos;
        $openPat = '/<phl:' . preg_quote($name, '/') . '(?=[\s\/>])/';
        $closeTag = "</phl:{$name}>";
        $closeLen = strlen($closeTag);

        while ($depth > 0) {
            $nextClose = strpos($src, $closeTag, $pos);
            if ($nextClose === false) {
                throw new PhlException("Eşleşmeyen <phl:{$name}> etiketi (kapanış etiketi eksik).", $path, $this->lineNumberAt($src, $startPos), "<phl:{$name}>", '', $this->debug);
            }

            if (preg_match($openPat, $src, $om, PREG_OFFSET_CAPTURE, $pos) && $om[0][1] < $nextClose) {
                [, $tagEnd, $selfClosing] = $this->scanOpenTagEnd($src, $om[0][1] + strlen($om[0][0]), $path, $name);
                if (!$selfClosing) {
                    $depth++;
                }
                $pos = $tagEnd;
            } else {
                $depth--;
                if ($depth === 0) {
                    return $nextClose;
                }
                $pos = $nextClose + $closeLen;
            }
        }

        return $pos;
    }

    private function buildComponentPhp(string $name, string $attrStr, string $inner, string $path): string
    {
        $this->recordDep($name);

        $props = [];
        preg_match_all('/(:?)([a-zA-Z0-9_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/s', trim($attrStr), $ms, PREG_SET_ORDER);
        foreach ($ms as $m) {
            $val = $m[3] !== '' ? $m[3] : ($m[4] ?? '');
            $props[] = var_export($m[2], true) . ' => ' . ($m[1] === ':' ? "({$this->compileExpr($val, $path, "<phl:{$name}>")})" : var_export($val, true));
        }

        $propsPhp = '[' . implode(', ', $props) . ']';
        $comp = var_export($name, true);

        if (trim($inner) === '') {
            return "<?php echo \$__phl->component({$comp}, {$propsPhp}); ?>";
        }

        $slots = [];
        $defaultSlot = (string) preg_replace_callback(
            '/<phl:slot\s+name=["\']([a-zA-Z0-9_-]+)["\']\s*>(.*?)<\/phl:slot>/s',
            function (array $m) use (&$slots): string {
                $slots[$m[1]] = $m[2];
                return '';
            },
            $inner
        );

        $php = '<?php $__slots = []; ?>';
        foreach ($slots as $slotName => $slotContent) {
            $php .= "<?php ob_start(); ?>{$slotContent}<?php \$__slots[" . var_export($slotName, true) . '] = (string) ob_get_clean(); ?>';
        }
        $php .= "<?php ob_start(); ?>{$defaultSlot}<?php \$__slots['default'] = trim((string) ob_get_clean()); ?>";
        $php .= "<?php echo \$__phl->component({$comp}, {$propsPhp}, \$__slots); ?>";

        return $php;
    }

    private function compileScopedStyles(string $src, string $path): string
    {
        if (!preg_match_all('/<style\s+scoped\b[^>]*>(.*?)<\/style>/si', $src, $sm)) {
            return $src;
        }

        $id = 'data-phl-' . substr(hash('sha256', $path), 0, 8);
        $cssParts = [];
        foreach ($sm[1] as $rawCss) {
            $cssParts[] = $this->scopeCssAst(trim($rawCss), $id);
        }

        $src = (string) preg_replace('/<style\s+scoped\b[^>]*>.*?<\/style>\s*/si', '', $src);
        $src = (string) preg_replace_callback('/<([a-zA-Z][a-zA-Z0-9:-]*)(\s[^>]*?)?(\/?)>/', function (array $m) use ($id): string {
            $t = strtolower($m[1]);
            if (in_array($t, ['html', 'head', 'meta', 'title', 'link', 'style', 'script', 'br', 'hr', 'slot'], true) || str_starts_with($t, 'phl:')) {
                return $m[0];
            }
            $attrs = $m[2] ?? '';
            if (str_contains($attrs, $id)) {
                return $m[0];
            }
            return "<{$m[1]}{$attrs} {$id}{$m[3]}>";
        }, $src);

        $combined = trim(implode("\n", $cssParts));
        return "<?php \$__phl->addStyle(" . var_export($id, true) . ", " . var_export($combined, true) . "); ?>\n" . $src;
    }

    /**
     * CSS sözdizimini (yorumlar, @media, @keyframes, pseudo-class/element, attribute, child/descendant) bozmadan scope eder.
     */
    private function scopeCssAst(string $css, string $scopeId): string
    {
        // CSS yorumlarını temizle
        $css = (string) preg_replace('/\/\*.*?\*\//s', '', $css);
        $len = strlen($css);
        $i = 0;

        return $this->parseCssBlock($css, $i, $len, $scopeId);
    }

    private function parseCssBlock(string $css, int &$i, int $len, string $scopeId, bool $insideKeyframes = false): string
    {
        $out = '';

        while ($i < $len) {
            // Boşlukları atla
            while ($i < $len && ctype_space($css[$i])) {
                $out .= $css[$i++];
            }
            if ($i >= $len) {
                break;
            }
            if ($css[$i] === '}') {
                $i++;
                return $out;
            }

            // Seçici veya at-rule başlığını oku
            $header = '';
            $sq = false;
            $dq = false;
            $paren = 0;
            while ($i < $len) {
                $ch = $css[$i];
                if ($ch === "'" && !$dq) {
                    $sq = !$sq;
                } elseif ($ch === '"' && !$sq) {
                    $dq = !$dq;
                } elseif (!$sq && !$dq) {
                    if ($ch === '(') {
                        $paren++;
                    } elseif ($ch === ')') {
                        $paren = max(0, $paren - 1);
                    } elseif (($ch === '{' || $ch === ';' || $ch === '}') && $paren === 0) {
                        break;
                    }
                }
                $header .= $ch;
                $i++;
            }

            if ($i >= $len) {
                $out .= $header;
                break;
            }

            $delim = $css[$i];
            if ($delim === '}') {
                $i++;
                $out .= $header;
                return $out;
            }

            if ($delim === ';') {
                $i++;
                $out .= $header . ';';
                continue;
            }

            // '{' bloğu başladı
            $i++;
            $trimmedHeader = trim($header);

            if (str_starts_with($trimmedHeader, '@')) {
                $isKeyframes = (bool) preg_match('/^@(?:-\w+-)?keyframes\b/i', $trimmedHeader);
                $inner = $this->parseCssBlock($css, $i, $len, $scopeId, $isKeyframes);
                $out .= $trimmedHeader . ' {' . $inner . '}';
            } elseif ($insideKeyframes) {
                $body = $this->readCssDeclarations($css, $i, $len);
                $out .= $trimmedHeader . ' {' . $body . '}';
            } else {
                $body = $this->readCssDeclarations($css, $i, $len);
                $scopedHeader = $this->scopeSelectorList($trimmedHeader, $scopeId);
                $out .= $scopedHeader . ' {' . $body . '}';
            }
        }

        return $out;
    }

    private function readCssDeclarations(string $css, int &$i, int $len): string
    {
        $body = '';
        $sq = false;
        $dq = false;
        while ($i < $len) {
            $ch = $css[$i++];
            if ($ch === "'" && !$dq) {
                $sq = !$sq;
            } elseif ($ch === '"' && !$sq) {
                $dq = !$dq;
            } elseif (!$sq && !$dq && $ch === '}') {
                return $body;
            }
            $body .= $ch;
        }
        return $body;
    }

    private function scopeSelectorList(string $selectorList, string $scopeId): string
    {
        $selectors = $this->splitCssSelectors($selectorList);
        $scoped = [];

        foreach ($selectors as $sel) {
            $sel = trim($sel);
            if ($sel === '') {
                continue;
            }

            // Seçicinin son bileşik (compound) parçasına pseudo-element/class öncesinde [data-phl-...] ekle
            // Ör: .card > h2:hover::before -> .card[data-phl] > h2[data-phl]:hover::before veya son parçaya ekle
            $parts = $this->splitCombinators($sel);
            $lastIdx = count($parts) - 1;
            $parts[$lastIdx] = $this->appendScopeToCompound($parts[$lastIdx], $scopeId);
            $scoped[] = implode('', $parts);
        }

        return implode(', ', $scoped);
    }

    /**
     * @return list<string>
     */
    private function splitCssSelectors(string $list): array
    {
        $res = [];
        $cur = '';
        $paren = 0;
        $bracket = 0;
        $sq = false;
        $dq = false;
        $len = strlen($list);

        for ($i = 0; $i < $len; $i++) {
            $ch = $list[$i];
            if ($ch === "'" && !$dq) {
                $sq = !$sq;
            } elseif ($ch === '"' && !$sq) {
                $dq = !$dq;
            } elseif (!$sq && !$dq) {
                if ($ch === '(') {
                    $paren++;
                } elseif ($ch === ')') {
                    $paren = max(0, $paren - 1);
                } elseif ($ch === '[') {
                    $bracket++;
                } elseif ($ch === ']') {
                    $bracket = max(0, $bracket - 1);
                } elseif ($ch === ',' && $paren === 0 && $bracket === 0) {
                    $res[] = $cur;
                    $cur = '';
                    continue;
                }
            }
            $cur .= $ch;
        }
        $res[] = $cur;
        return $res;
    }

    /**
     * @return list<string>
     */
    private function splitCombinators(string $selector): array
    {
        $parts = [];
        $cur = '';
        $paren = 0;
        $bracket = 0;
        $sq = false;
        $dq = false;
        $len = strlen($selector);

        for ($i = 0; $i < $len; $i++) {
            $ch = $selector[$i];
            if ($ch === "'" && !$dq) {
                $sq = !$sq;
            } elseif ($ch === '"' && !$sq) {
                $dq = !$dq;
            } elseif (!$sq && !$dq) {
                if ($ch === '(') {
                    $paren++;
                } elseif ($ch === ')') {
                    $paren = max(0, $paren - 1);
                } elseif ($ch === '[') {
                    $bracket++;
                } elseif ($ch === ']') {
                    $bracket = max(0, $bracket - 1);
                } elseif ($paren === 0 && $bracket === 0 && ($ch === ' ' || $ch === '>' || $ch === '+' || $ch === '~')) {
                    if ($cur !== '') {
                        $parts[] = $cur;
                        $cur = '';
                    }
                    $parts[] = $ch;
                    continue;
                }
            }
            $cur .= $ch;
        }
        if ($cur !== '') {
            $parts[] = $cur;
        }
        return $parts;
    }

    private function appendScopeToCompound(string $compound, string $scopeId): string
    {
        $len = strlen($compound);
        $bracket = 0;
        $paren = 0;
        $sq = false;
        $dq = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $compound[$i];
            if ($ch === "'" && !$dq) {
                $sq = !$sq;
            } elseif ($ch === '"' && !$sq) {
                $dq = !$dq;
            } elseif (!$sq && !$dq) {
                if ($ch === '[') {
                    $bracket++;
                } elseif ($ch === ']') {
                    $bracket = max(0, $bracket - 1);
                } elseif ($ch === '(') {
                    $paren++;
                } elseif ($ch === ')') {
                    $paren = max(0, $paren - 1);
                } elseif ($ch === ':' && $bracket === 0 && $paren === 0) {
                    return substr($compound, 0, $i) . "[{$scopeId}]" . substr($compound, $i);
                }
            }
        }

        return $compound . "[{$scopeId}]";
    }

    private function pipeExpr(string $expr, bool $raw, string $path): string
    {
        $parts = $this->splitPipes($expr);
        $out = $this->compileExpr(trim((string) array_shift($parts)), $path, '{{ }}');

        foreach ($parts as $f) {
            $f = trim($f);
            if ($f === 'raw') {
                $raw = true;
                continue;
            }
            if ($f === 'e' || $f === 'escape') {
                $raw = false;
                continue;
            }
            if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\((.*)\)$/s', $f, $fm)) {
                $args = trim($fm[2]);
                $compiledArgs = $args !== '' ? $this->compileExpr($args, $path, 'filter') : '';
                $out = $compiledArgs !== ''
                    ? "\$__phl->applyFilter(" . var_export($fm[1], true) . ", {$out}, {$compiledArgs})"
                    : "\$__phl->applyFilter(" . var_export($fm[1], true) . ", {$out})";
            } else {
                $out = "\$__phl->applyFilter(" . var_export($f, true) . ", {$out})";
            }
        }

        return $raw ? $out : "\$__phl->esc({$out})";
    }

    /**
     * Güvenli Expression Parser:
     * Yalnızca değişken/dizi/public property erişimi, karşılaştırma, mantık, aritmetik,
     * ternary, null coalescing ve whitelist içindeki fonksiyonlara izin verir.
     */
    private function compileExpr(string $expr, string $path = '', string $directive = ''): string
    {
        $out = '';
        $len = strlen($expr);
        $i = 0;

        while ($i < $len) {
            $ch = $expr[$i];

            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $start = $i++;
                while ($i < $len) {
                    if ($expr[$i] === $quote && $expr[$i - 1] !== '\\') {
                        $i++;
                        break;
                    }
                    $i++;
                }
                $out .= substr($expr, $start, $i - $start);
                continue;
            }

            if (ctype_digit($ch)) {
                $start = $i;
                while ($i < $len && (ctype_digit($expr[$i]) || $expr[$i] === '.')) {
                    $i++;
                }
                $out .= substr($expr, $start, $i - $start);
                continue;
            }

            if ($ch === '~') {
                $out .= '.';
                $i++;
                continue;
            }

            // PHP backtick veya nesne metot çağrısı (->, ::) engeli
            if ($ch === '`') {
                throw new PhlException('Şablon ifadelerinde backtick kullanılamaz.', $path, 0, $directive, $expr, $this->debug);
            }
            if (($ch === '-' && $i + 1 < $len && $expr[$i + 1] === '>') || ($ch === ':' && $i + 1 < $len && $expr[$i + 1] === ':')) {
                throw new PhlException('Güvenlik: Şablon ifadelerinde doğrudan metot/statik çağrı (-> / ::) yapılamaz; nokta notasyonu kullanın.', $path, 0, $directive, $expr, $this->debug);
            }

            if (ctype_alpha($ch) || $ch === '_' || $ch === '$') {
                $start = $i;
                if ($ch === '$') {
                    $i++;
                }
                while ($i < $len && (ctype_alnum($expr[$i]) || $expr[$i] === '_' || $expr[$i] === '.')) {
                    $i++;
                }
                $cleanToken = ltrim(substr($expr, $start, $i - $start), '$');
                $lower = strtolower($cleanToken);

                if (in_array($lower, ['true', 'false', 'null'], true)) {
                    $out .= $lower;
                    continue;
                }
                if ($lower === 'and') {
                    $out .= '&&';
                    continue;
                }
                if ($lower === 'or') {
                    $out .= '||';
                    continue;
                }
                if ($lower === 'not') {
                    $out .= '!';
                    continue;
                }

                $j = $i;
                while ($j < $len && $expr[$j] === ' ') {
                    $j++;
                }
                if ($j < $len && $expr[$j] === '(') {
                    if (!in_array($cleanToken, $this->safeFunctions, true)) {
                        throw new PhlException("Güvenlik: '{$cleanToken}()' fonksiyonu şablon ifadelerinde izinli değildir.", $path, 0, $directive, $expr, $this->debug);
                    }
                    if ($cleanToken === 'hasSlot') {
                        $out .= '$__phl->hasSlot($__ctx, ';
                        $i = $j + 1;
                    } else {
                        $out .= $cleanToken;
                    }
                    continue;
                }

                // Değişken / nokta yolu
                $compiledVar = '$__phl->get($__ctx, ' . var_export($cleanToken, true) . ')';

                // Köşeli parantez erişimi: items[0] veya items[key]
                while ($i < $len && $expr[$i] === '[') {
                    $bracketEnd = $this->findMatchingBracket($expr, $i);
                    $innerIdx = substr($expr, $i + 1, $bracketEnd - $i - 1);
                    $compiledIdx = $this->compileExpr($innerIdx, $path, $directive);
                    $compiledVar = "({$compiledVar}[{$compiledIdx}] ?? null)";
                    $i = $bracketEnd + 1;
                }

                $out .= $compiledVar;
                continue;
            }

            $out .= $ch;
            $i++;
        }

        return $out;
    }

    private function findMatchingBracket(string $expr, int $openPos): int
    {
        $depth = 1;
        $len = strlen($expr);
        $sq = false;
        $dq = false;
        for ($i = $openPos + 1; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($ch === "'" && !$dq) {
                $sq = !$sq;
            } elseif ($ch === '"' && !$sq) {
                $dq = !$dq;
            } elseif (!$sq && !$dq) {
                if ($ch === '[') {
                    $depth++;
                } elseif ($ch === ']') {
                    $depth--;
                    if ($depth === 0) {
                        return $i;
                    }
                }
            }
        }
        return $len - 1;
    }

    /**
     * @return list<string>
     */
    private function splitPipes(string $expr): array
    {
        $parts = [];
        $cur = '';
        $len = strlen($expr);
        $depth = 0;
        $sq = false;
        $dq = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            $prev = $i > 0 ? $expr[$i - 1] : '';
            $next = $i + 1 < $len ? $expr[$i + 1] : '';

            if ($ch === "'" && !$dq && $prev !== '\\') {
                $sq = !$sq;
            } elseif ($ch === '"' && !$sq && $prev !== '\\') {
                $dq = !$dq;
            } elseif (!$sq && !$dq) {
                if ($ch === '(' || $ch === '[') {
                    $depth++;
                } elseif ($ch === ')' || $ch === ']') {
                    $depth = max(0, $depth - 1);
                } elseif ($ch === '|' && $depth === 0 && $next !== '|' && $prev !== '|') {
                    $parts[] = $cur;
                    $cur = '';
                    continue;
                }
            }
            $cur .= $ch;
        }
        $parts[] = $cur;
        return $parts;
    }

    private function directive(string $src, string $path, string $name, callable $cb): string
    {
        $offset = 0;
        $pat = '/@' . preg_quote($name, '/') . '\s*\(/';
        while (preg_match($pat, $src, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $m[0][1];
            $open = $start + strlen($m[0][0]) - 1;
            [$args, $endPos] = $this->extractBalancedParens($src, $open, $path, '@' . $name);
            $rep = $cb($args);
            $src = substr_replace($src, $rep, $start, $endPos - $start);
            $offset = $start + strlen($rep);
        }
        return $src;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function extractBalancedParens(string $src, int $openPos, string $path, string $directive): array
    {
        $len = strlen($src);
        $depth = 1;
        $sq = false;
        $dq = false;
        $i = $openPos + 1;

        for (; $i < $len && $depth > 0; $i++) {
            $c = $src[$i];
            $p = $src[$i - 1];
            if ($c === "'" && !$dq && $p !== '\\') {
                $sq = !$sq;
            } elseif ($c === '"' && !$sq && $p !== '\\') {
                $dq = !$dq;
            } elseif (!$sq && !$dq) {
                if ($c === '(') {
                    $depth++;
                } elseif ($c === ')') {
                    $depth--;
                }
            }
        }

        if ($depth !== 0) {
            throw new PhlException("Kapanmamış parantez.", $path, $this->lineNumberAt($src, $openPos), $directive, '', $this->debug);
        }

        return [trim(substr($src, $openPos + 1, ($i - 1) - ($openPos + 1))), $i];
    }

    private function lineNumberAt(string $src, int $offset): int
    {
        return substr_count(substr($src, 0, max(0, $offset)), "\n") + 1;
    }

    private function lineAt(string $src, string $needle, int $offset = 0): int
    {
        $pos = strpos($src, $needle, $offset);
        return $pos === false ? 1 : $this->lineNumberAt($src, $pos);
    }

    private function registerDefaultFilters(): void
    {
        $this->filters = [
            'upper'      => static fn (mixed $v): string => mb_strtoupper((string) $v, 'UTF-8'),
            'lower'      => static fn (mixed $v): string => mb_strtolower((string) $v, 'UTF-8'),
            'title'      => static fn (mixed $v): string => mb_convert_case((string) $v, MB_CASE_TITLE, 'UTF-8'),
            'capitalize' => static fn (mixed $v): string => mb_strtoupper(mb_substr((string) $v, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr((string) $v, 1, null, 'UTF-8'),
            'trim'       => static fn (mixed $v, string $chars = " \n\r\t\v\0"): string => trim((string) $v, $chars),
            'length'     => static fn (mixed $v): int => is_countable($v) ? count($v) : mb_strlen((string) $v, 'UTF-8'),
            'number'     => static fn (mixed $v, int $dec = 2): string => number_format((float) $v, $dec, ',', '.'),
            'tl'         => static fn (mixed $v): string => number_format((float) $v, 2, ',', '.') . ' ₺',
            'currency'   => static fn (mixed $v, string $symbol = '₺', int $dec = 2): string => number_format((float) $v, $dec, ',', '.') . ' ' . $symbol,
            'default'    => static fn (mixed $v, mixed $fb = ''): mixed => ($v === null || $v === '') ? $fb : $v,
            'truncate'   => static fn (mixed $v, int $max = 50, string $suffix = '...'): string => mb_strlen((string) $v, 'UTF-8') > $max
                ? mb_substr((string) $v, 0, $max, 'UTF-8') . $suffix
                : (string) $v,
            'date'       => static fn (mixed $v, string $fmt = 'd.m.Y H:i'): string => is_numeric($v)
                ? date($fmt, (int) $v)
                : date($fmt, strtotime((string) $v) ?: time()),
            'nl2br'      => static fn (mixed $v): string => nl2br(htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
            'json'       => static fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'slug'       => static function (mixed $v): string {
                $map = ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'Ç' => 'c', 'Ğ' => 'g', 'İ' => 'i', 'Ö' => 'o', 'Ş' => 's', 'Ü' => 'u'];
                $str = mb_strtolower(strtr((string) $v, $map), 'UTF-8');
                $str = (string) preg_replace('/[^a-z0-9]+/', '-', $str);
                return trim($str, '-');
            },
            'first'      => static function (mixed $v): mixed {
                if (is_array($v)) {
                    return $v === [] ? null : reset($v);
                }
                return mb_substr((string) $v, 0, 1, 'UTF-8');
            },
            'last'       => static function (mixed $v): mixed {
                if (is_array($v)) {
                    return $v === [] ? null : end($v);
                }
                $s = (string) $v;
                return $s === '' ? '' : mb_substr($s, -1, 1, 'UTF-8');
            },
            'join'       => static fn (mixed $v, string $glue = ', '): string => is_array($v) ? implode($glue, $v) : (string) $v,
            'replace'    => static fn (mixed $v, string $search, string $replace = ''): string => str_replace($search, $replace, (string) $v),
            'filesize'   => static function (mixed $bytes, int $precision = 2): string {
                $b = max(0, (float) $bytes);
                $units = ['B', 'KB', 'MB', 'GB', 'TB'];
                $pow = $b > 0 ? (int) floor(log($b, 1024)) : 0;
                $pow = min($pow, count($units) - 1);
                return round($b / (1024 ** $pow), $precision) . ' ' . $units[$pow];
            },
        ];
    }
}

if (!function_exists('phl')) {
    /**
     * @param array<string, mixed> $data
     */
    function phl(string $view, array $data = []): string
    {
        return Phl::instance()->render($view, $data);
    }
}
