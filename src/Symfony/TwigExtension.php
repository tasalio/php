<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Tasalio\Client;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `{{ tasalio_meta() }}` in a page's `<head>`: the browser SDK continues the request's trace.
 *
 * @internal
 */
final class TwigExtension extends AbstractExtension
{
    public function __construct(private readonly Client $tasalio)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('tasalio_meta', $this->tasalio->traceMeta(...), ['is_safe' => ['html']])];
    }
}
