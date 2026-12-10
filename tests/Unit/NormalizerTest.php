<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tasalio\Internal\Normalizer;

/**
 * The bounds on the walk: a value can be enormous, nested without end or hold itself, and what
 * comes out is still one JSON-encodable property, without running any of the app's code.
 */
final class NormalizerTest extends TestCase
{
    public function testObjectsAreNamedNeverAskedToDescribeThemselves(): void
    {
        /** @var \ArrayObject<int, string> $calls */
        $calls = new \ArrayObject();
        $model = new class($calls) implements \JsonSerializable, \Stringable {
            public string $visible = 'public';

            /** @param \ArrayObject<int, string> $calls */
            public function __construct(private readonly \ArrayObject $calls)
            {
            }

            public function jsonSerialize(): mixed
            {
                $this->calls->append('jsonSerialize');

                return ['appended' => 'ran a query'];
            }

            public function __toString(): string
            {
                $this->calls->append('__toString');

                return 'ran a query';
            }
        };
        $plain = new \stdClass();
        $plain->amount = 42;
        $plain->model = $model;

        $out = (new Normalizer())->normalize(['model' => $model, 'list' => new \ArrayObject([1]), 'plain' => $plain, 'array' => ['model' => $model]]);

        self::assertSame([
            'model' => 'JsonSerializable@anonymous',
            'list' => 'ArrayObject',
            'plain' => ['amount' => 42, 'model' => 'JsonSerializable@anonymous'],
            'array' => ['model' => 'JsonSerializable@anonymous'],
        ], $out);
        self::assertSame([], $calls->getArrayCopy());
        self::assertSame(['plan' => 'pro'], (new Normalizer())->tags(['worse' => [], 'plan' => 'pro']));
    }

    public function testOneCallVisitsABoundedNumberOfValues(): void
    {
        $dropped = [];
        $out = (new Normalizer())->normalize(
            ['wide' => range(1, 50_000), 'after' => 'x', 'later' => [1, 2]],
            static function (string $key, string $reason) use (&$dropped): void {
                $dropped[] = [$key, $reason];
            },
        );

        self::assertIsArray($out['wide']);
        self::assertCount(10_000, $out['wide']);
        self::assertSame([['wide', 'truncated'], ['later', 'truncated']], $dropped);
        self::assertSame('x', $out['after']);
        self::assertSame([], $out['later']);
        self::assertNotFalse(json_encode($out));
    }

    public function testArraysThatHoldThemselvesAndNestingOfAnyDepthEndAtTheDepthLimit(): void
    {
        $self = ['child' => ['again' => null]];
        $self['child']['again'] = &$self;
        $deep = [];
        for ($i = 0; $i < 20_000; ++$i) {
            $deep = ['n' => $deep];
        }

        $out = (new Normalizer())->normalize(['self' => $self, 'deep' => $deep]);

        self::assertSame(['self' => ['child' => ['again' => '[Object(1)]']], 'deep' => ['n' => ['n' => '[Object(1)]']]], $out);
    }
}
