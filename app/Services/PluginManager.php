<?php

namespace App\Services;

use App\Contracts\GatewayInterface;
use App\Contracts\ModuleInterface;
use App\Contracts\ProvisioningInterface;
use App\Contracts\RegistrarInterface;
use App\Models\Plugin;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ReflectionClass;

class PluginManager
{
    /**
     * Map plugin types to their required contract interface.
     *
     * @var array<string, class-string>
     */
    private const CONTRACT_MAP = [
        'provisioning' => ProvisioningInterface::class,
        'registrar' => RegistrarInterface::class,
        'gateway' => GatewayInterface::class,
        'module' => ModuleInterface::class,
    ];

    /**
     * In-memory list of plugins skipped due to incompatibility in the current request.
     *
     * @var array<string, array{type: string, provider: string, file: string, reason: string}>
     */
    private array $incompatiblePlugins = [];

    /**
     * Determine whether plugin booting should be skipped (e.g. during system update).
     *
     * @return bool
     */
    public static function shouldSkipPluginBoot(): bool
    {
        if (!app()->runningInConsole()) {
            $request = app('request');
            if ($request && $request->is('admin/update', 'admin/update/*')) {
                return true;
            }
        }

        try {
            $status = UpdateService::readStatus();
            if (($status['state'] ?? 'idle') === 'running') {
                return true;
            }
        } catch (\Throwable $e) {
            return false;
        }

        return false;
    }

    /**
     * Return plugins skipped during the current lifecycle due to incompatible signatures or load errors.
     *
     * @return array<int, array{type: string, provider: string, file: string, reason: string}>
     */
    public function getIncompatiblePlugins(): array
    {
        return array_values($this->incompatiblePlugins);
    }

    /**
     * Get available plugin providers with manifests and configuration schemas.
     *
     * @param string $type
     * @return array<int, array<string, mixed>>
     */
    public function getAvailableProviders(string $type): array
    {
        $folderName = Str::plural(ucfirst($type));
        $path = base_path("plugin/{$folderName}");

        if (!File::exists($path)) {
            return [];
        }

        $providers = [];
        $directories = File::directories($path);

        foreach ($directories as $dir) {
            $jsonPath = $dir . '/plugin.json';

            if (!File::exists($jsonPath)) {
                continue;
            }

            try {
                $manifest = json_decode(file_get_contents($jsonPath), true);

                if (($manifest['type'] ?? '') !== $type) {
                    continue;
                }

                $providerName = $manifest['provider'];
                $studlyProvider = Str::studly($providerName);
                $classFile = "{$dir}/{$studlyProvider}" . ucfirst($type) . '.php';
                $className = "Plugins\\{$folderName}\\{$studlyProvider}\\{$studlyProvider}" . ucfirst($type);

                $schema = [];
                $incompatibility = $this->checkPluginCompatibility($type, $providerName, $classFile);

                if ($incompatibility !== null) {
                    $this->recordIncompatible($type, $providerName, $classFile, $incompatibility);
                    $providers[] = array_merge($manifest, [
                        'schema' => [],
                        'incompatible' => true,
                        'incompatibility_reason' => $incompatibility,
                    ]);
                    continue;
                }

                if (class_exists($className)) {
                    $instance = new $className(app());
                    $schema = $instance->getConfigSchema();
                }

                $providers[] = array_merge($manifest, ['schema' => $schema]);
            } catch (\Throwable $e) {
                Log::error("Failed to inspect plugin provider in [{$dir}]: " . $e->getMessage());
            }
        }

        return $providers;
    }

    /**
     * Boot plugin instance from database model with dependency injection.
     *
     * @param \App\Models\Plugin $plugin
     * @return mixed|null
     */
    public function bootInstance(Plugin $plugin)
    {
        if (self::shouldSkipPluginBoot()) {
            return null;
        }

        $typePlural = Str::plural(ucfirst($plugin->type));
        $provider = $plugin->provider;
        $studlyProvider = Str::studly($provider);

        $classFile = base_path("plugin/{$typePlural}/{$studlyProvider}/{$studlyProvider}" . ucfirst($plugin->type) . '.php');
        $className = "Plugins\\{$typePlural}\\{$studlyProvider}\\{$studlyProvider}" . ucfirst($plugin->type);

        $incompatibility = $this->checkPluginCompatibility($plugin->type, $provider, $classFile);
        if ($incompatibility !== null) {
            $this->recordIncompatible($plugin->type, $provider, $classFile, $incompatibility);
            return null;
        }

        try {
            if (class_exists($className)) {
                $instance = new $className(app());

                $instance->setInstanceConfig($plugin->config ?? []);

                if (method_exists($instance, 'setPluginModel')) {
                    $instance->setPluginModel($plugin);
                }

                return $instance;
            }
        } catch (\Throwable $e) {
            $this->recordIncompatible($plugin->type, $provider, $classFile, $e->getMessage());
        }

        return null;
    }

    /**
     * Check plugin PHP file for parameter-count incompatibilities against its contract interface
     * BEFORE Composer autoloads the file (avoids uncatchable PHP compile-time fatal errors).
     *
     * @param string $type
     * @param string $provider
     * @param string $classFile
     * @return string|null Error message when incompatible, or null when safe to load.
     */
    public function checkPluginCompatibility(string $type, string $provider, string $classFile): ?string
    {
        $interface = self::CONTRACT_MAP[strtolower($type)] ?? null;
        if (!$interface || !interface_exists($interface) || !is_file($classFile)) {
            return null;
        }

        $mtime = @filemtime($classFile) ?: 0;
        $cacheKey = 'plugin_compat_' . sha1("{$classFile}|{$mtime}|{$interface}|" . config('app.version'));

        try {
            return Cache::remember($cacheKey, now()->addMinutes(10), function () use ($classFile, $interface) {
                return $this->analyzeFileCompatibility($classFile, $interface);
            });
        } catch (\Throwable $e) {
            return $this->analyzeFileCompatibility($classFile, $interface);
        }
    }

    /**
     * Inspect top-level class method signatures using PHP tokens against interface reflection.
     *
     * @param string $classFile
     * @param class-string $interface
     * @return string|null
     */
    private function analyzeFileCompatibility(string $classFile, string $interface): ?string
    {
        $source = @file_get_contents($classFile);
        if ($source === false) {
            return null;
        }

        $pluginMethods = $this->extractClassMethodSignatures($source);
        if (empty($pluginMethods)) {
            return null;
        }

        $reflection = new ReflectionClass($interface);

        foreach ($reflection->getMethods() as $method) {
            $methodName = strtolower($method->getName());
            if (!isset($pluginMethods[$methodName])) {
                continue;
            }

            $sig = $pluginMethods[$methodName];
            if ($sig['variadic']) {
                continue;
            }

            $ifaceRequired = $method->getNumberOfRequiredParameters();
            $ifaceTotal = $method->getNumberOfParameters();

            if ($sig['total'] < $ifaceRequired) {
                return sprintf(
                    'Method %s() signature is incompatible with %s (requires at least %d parameter(s), plugin accepts %d).',
                    $method->getName(),
                    class_basename($interface),
                    $ifaceRequired,
                    $sig['total'],
                );
            }

            if ($sig['required'] > $ifaceTotal) {
                return sprintf(
                    'Method %s() signature is incompatible with %s (accepts at most %d parameter(s), plugin requires %d).',
                    $method->getName(),
                    class_basename($interface),
                    $ifaceTotal,
                    $sig['required'],
                );
            }
        }

        return null;
    }

    /**
     * Extract method parameter counts from the first top-level class in PHP source via token_get_all().
     *
     * @param string $source
     * @return array<string, array{required: int, total: int, variadic: bool}>
     */
    private function extractClassMethodSignatures(string $source): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $methods = [];

        $inClass = false;
        $braceDepth = 0;
        $classBraceDepth = -1;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_array($token) && $token[0] === T_CLASS && !$inClass) {
                // Skip ::class constants and anonymous classes ("new class")
                $prev = $this->prevSignificantToken($tokens, $i);
                if (is_array($prev) && in_array($prev[0], [T_DOUBLE_COLON, T_NEW], true)) {
                    continue;
                }

                // Wait for opening brace of class body
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j] === '{') {
                        $inClass = true;
                        $classBraceDepth = $braceDepth + 1;
                        $braceDepth++;
                        $i = $j;
                        break;
                    }
                }
                continue;
            }

            if ($token === '{') {
                $braceDepth++;
                continue;
            }

            if (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $braceDepth++;
                continue;
            }

            if ($token === '}') {
                $braceDepth--;
                if ($inClass && $braceDepth < $classBraceDepth) {
                    break;
                }
                continue;
            }

            if (!$inClass || $braceDepth !== $classBraceDepth) {
                continue;
            }

            if (is_array($token) && $token[0] === T_FUNCTION) {
                $nameToken = $this->nextSignificantToken($tokens, $i + 1, $nameIdx);
                if (!is_array($nameToken) || $nameToken[0] !== T_STRING) {
                    continue;
                }

                $methodName = strtolower($nameToken[1]);

                // Find parameter list parentheses
                $openParen = $this->findTokenIndex($tokens, $nameIdx + 1, '(');
                if ($openParen === null) {
                    continue;
                }

                $methods[$methodName] = $this->parseParameterCounts($tokens, $openParen);
                $i = $openParen;
            }
        }

        return $methods;
    }

    /**
     * Parse required/total/variadic parameter counts starting at the opening parenthesis index.
     *
     * @param array<int, array<int, mixed>|string> $tokens
     * @param int $openParen
     * @return array{required: int, total: int, variadic: bool}
     */
    private function parseParameterCounts(array $tokens, int $openParen): array
    {
        $count = count($tokens);
        $parenDepth = 1;
        $bracketDepth = 0;

        $total = 0;
        $required = 0;
        $variadic = false;

        $hasContent = false;
        $hasDefault = false;
        $isVariadicParam = false;

        for ($i = $openParen + 1; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token === '(') {
                $parenDepth++;
                continue;
            }

            if ($token === ')') {
                $parenDepth--;
                if ($parenDepth === 0) {
                    if ($hasContent) {
                        $total++;
                        if (!$hasDefault && !$isVariadicParam) {
                            $required++;
                        }
                    }
                    break;
                }
                continue;
            }

            if ($token === '[') {
                $bracketDepth++;
                continue;
            }

            if ($token === ']') {
                $bracketDepth--;
                continue;
            }

            if ($parenDepth !== 1 || $bracketDepth !== 0) {
                continue;
            }

            if ($token === ',') {
                if ($hasContent) {
                    $total++;
                    if (!$hasDefault && !$isVariadicParam) {
                        $required++;
                    }
                }
                $hasContent = false;
                $hasDefault = false;
                $isVariadicParam = false;
                continue;
            }

            if ($token === '=') {
                $hasDefault = true;
                continue;
            }

            if (is_array($token) && $token[0] === T_ELLIPSIS) {
                $variadic = true;
                $isVariadicParam = true;
                $hasContent = true;
                continue;
            }

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $hasContent = true;
        }

        return [
            'required' => $required,
            'total' => $total,
            'variadic' => $variadic,
        ];
    }

    /**
     * Find the previous non-whitespace, non-comment token.
     */
    private function prevSignificantToken(array $tokens, int $index)
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $t = $tokens[$i];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $t;
        }

        return null;
    }

    /**
     * Find the next non-whitespace, non-comment token and output its index.
     */
    private function nextSignificantToken(array $tokens, int $start, ?int &$foundIdx = null)
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $foundIdx = $i;
            return $t;
        }

        $foundIdx = null;
        return null;
    }

    /**
     * Find index of the next matching single-character token at the same level.
     */
    private function findTokenIndex(array $tokens, int $start, string $char): ?int
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            if ($tokens[$i] === $char) {
                return $i;
            }
            if ($tokens[$i] === ';' || $tokens[$i] === '{') {
                return null;
            }
        }

        return null;
    }

    /**
     * Record and log an incompatible plugin once per request.
     */
    private function recordIncompatible(string $type, string $provider, string $file, string $reason): void
    {
        $key = strtolower("{$type}/{$provider}");

        if (isset($this->incompatiblePlugins[$key])) {
            return;
        }

        $this->incompatiblePlugins[$key] = [
            'type' => $type,
            'provider' => $provider,
            'file' => $file,
            'reason' => $reason,
        ];

        Log::error("Skipped incompatible plugin [{$type}/{$provider}]: {$reason}");
    }

    /**
     * Get grouped navigation items for the Admin area from all active plugins.
     *
     * @return array
     */
    public function getNavigationAdmin(): array
    {
        return $this->getNavigation('getNavigationAdmin');
    }

    /**
     * Get grouped navigation items for the Client area from all active plugins.
     *
     * @return array
     */
    public function getNavigationClient(): array
    {
        return $this->getNavigation('getNavigationClient');
    }

    /**
     * Get grouped navigation items for the Portal area from all active plugins.
     *
     * @return array
     */
    public function getNavigationPortal(): array
    {
        return $this->getNavigation('getNavigationPortal');
    }

    /**
     * Get grouped navigation items for a specific area from all active plugins.
     *
     * @param string $method
     * @return array
     */
    private function getNavigation(string $method): array
    {
        if (self::shouldSkipPluginBoot()) {
            return [];
        }

        $menus = [];
        $activePlugins = Plugin::where('is_active', true)->get();

        foreach ($activePlugins as $pluginRecord) {
            try {
                $pluginInstance = $this->bootInstance($pluginRecord);

                if ($pluginInstance && method_exists($pluginInstance, $method)) {
                    $typeTitle = ucfirst(Str::singular($pluginRecord->type));

                    $navItems = $pluginInstance->$method();
                    if (!empty($navItems)) {
                        $filteredItems = array_filter($navItems, function ($item) {
                            if (isset($item['auth'])) {
                                if ($item['auth'] === true && !Auth::check()) {
                                    return false;
                                }
                                if ($item['auth'] === false && Auth::check()) {
                                    return false;
                                }
                            }

                            if (!empty($item['permission'])) {
                                return Auth::check() && Auth::user()->can($item['permission']);
                            }

                            return true;
                        });

                        if (!empty($filteredItems)) {
                            $menus[$typeTitle] = array_merge($menus[$typeTitle] ?? [], $filteredItems);
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::error("Failed to load navigation for plugin [{$pluginRecord->type}/{$pluginRecord->provider}]: " . $e->getMessage());
            }
        }

        return $menus;
    }
}
