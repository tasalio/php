<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The public API, as `tests/api.json` lists it: a change to it is a decision, made by updating the
 * snapshot (`UPDATE_API=1 vendor/bin/phpunit --filter ArchitectureTest`). What lives in `Internal`
 * is final and `@internal`, never part of it.
 */
final class ArchitectureTest extends TestCase
{
    private const SNAPSHOT = __DIR__.'/../api.json';

    public function testInternalClassesAreFinalAndInternal(): void
    {
        foreach (self::classes() as $class) {
            if (str_starts_with($class->getName(), 'Tasalio\\Internal\\')) {
                self::assertTrue($class->isFinal() || $class->isInterface() || $class->isTrait(), $class->getName().' is not final');
                self::assertStringContainsString('@internal', (string) $class->getDocComment(), $class->getName().' is not @internal');
            }
        }
    }

    public function testThePublicApiMatchesTheSnapshot(): void
    {
        $api = [];
        foreach (self::classes() as $class) {
            if (str_starts_with($class->getName(), 'Tasalio\\Internal\\') || str_contains((string) $class->getDocComment(), '@internal')) {
                continue;
            }
            $members = [];
            foreach ($class->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
                if ($constant->getDeclaringClass()->getName() === $class->getName()) {
                    $members[] = 'const '.$constant->getName();
                }
            }
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class->getName() || str_contains((string) $method->getDocComment(), '@internal')) {
                    continue;
                }
                // PHP 8.5 names `self` as the class; older versions keep `self`.
                $type = static fn (?\ReflectionType $t): string => (string) preg_replace('/\bself\b/', $class->getName(), (string) ($t ?? 'mixed'));
                $params = array_map(static fn (\ReflectionParameter $p): string => $type($p->getType()).' $'.$p->getName().($p->isDefaultValueAvailable() ? ' = '.json_encode($p->getDefaultValue(), \JSON_THROW_ON_ERROR) : ''), $method->getParameters());
                $members[] = ($method->isStatic() ? 'static ' : '').$method->getName().'('.implode(', ', $params).')'.($method->hasReturnType() ? ': '.$type($method->getReturnType()) : '');
            }
            $api[$class->getName()] = $members;
        }
        ksort($api);
        $json = json_encode($api, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
        if (getenv('UPDATE_API') === '1') {
            file_put_contents(self::SNAPSHOT, $json);
        }

        self::assertSame(str_replace("\r\n", "\n", (string) @file_get_contents(self::SNAPSHOT)), $json, 'the public API changed; if on purpose, update tests/api.json');
    }

    /**
     * @return list<\ReflectionClass<object>>
     */
    private static function classes(): array
    {
        $root = \dirname(__DIR__, 2).'/src/';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $name = 'Tasalio\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), \strlen($root)));
            if (class_exists($name) || interface_exists($name)) {
                $classes[] = new \ReflectionClass($name);
            }
        }
        usort($classes, static fn (\ReflectionClass $a, \ReflectionClass $b): int => strcmp($a->getName(), $b->getName()));

        return $classes;
    }
}
