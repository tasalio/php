<?php

declare(strict_types=1);

namespace Tasalio\Laravel\Console;

use Illuminate\Console\Command;

/**
 * Writes the key to `.env` and adds the `tasalio` channel to the log stack.
 *
 * @internal wired up by the bundle or the service provider
 */
final class InstallCommand extends Command
{
    protected $signature = 'tasalio:install {--key= : The project key, tsl_sk_…}';

    protected $description = 'Set up Tasalio: the key in .env, and logs in the stack';

    public function handle(): int
    {
        $key = $this->option('key');
        if (!\is_string($key) || $key === '') {
            $key = $this->secret('Your Tasalio key (tsl_sk_…)');
        }
        if (!\is_string($key) || preg_match('/^tsl_(sk|pk)_\w+$/', $key) !== 1) {
            $this->error('That does not look like a Tasalio key (tsl_sk_… or tsl_pk_…).');

            return self::FAILURE;
        }
        $path = $this->laravel->basePath('.env');
        $env = is_file($path) ? (string) file_get_contents($path) : '';
        $env = self::set($env, 'TASALIO_KEY', $key);
        if (preg_match('/^LOG_STACK=(.*)$/m', $env, $m) === 1) {
            $channels = array_filter(array_map('trim', explode(',', trim($m[1], "\"' "))));
            if (!\in_array('tasalio', $channels, true)) {
                $env = self::set($env, 'LOG_STACK', implode(',', [...$channels, 'tasalio']));
            }
        } else {
            $env = self::set($env, 'LOG_STACK', 'single,tasalio');
        }
        file_put_contents($path, $env);

        $this->info('Tasalio is set up. Logs go to it when LOG_CHANNEL=stack.');
        $this->line('Check it with: php artisan tasalio:test');

        return self::SUCCESS;
    }

    private static function set(string $env, string $name, string $value): string
    {
        $line = $name.'='.$value;
        if (preg_match('/^'.$name.'=.*$/m', $env) === 1) {
            return (string) preg_replace('/^'.$name.'=.*$/m', $line, $env);
        }

        return rtrim($env, "\n")."\n".$line."\n";
    }
}
