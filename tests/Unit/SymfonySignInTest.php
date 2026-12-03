<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Tasalio\Symfony\TasalioBundle;
use Tasalio\Tests\Support\RecordingTransport;

final class SymfonySignInTest extends TestCase
{
    public function testTheSignedInUserIsLinkedToTheVisitorsDevice(): void
    {
        $transport = new RecordingTransport();
        $tokens = new TokenStorage();
        $client = TasalioBundle::client(['key' => 'tsl_sk_unit', 'transport' => $transport, 'autoFlush' => false, 'logger' => static function (): void {}], $tokens);
        $client->scopeFromRequest(['headers' => ['baggage' => 'tasalio.device_id=dev-1']]);
        $client->track('anonymous');
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('42', null), 'main'));
        $client->track('signed_in');
        $client->flush();

        self::assertSame([['user_id' => '42', 'device_id' => 'dev-1']], $transport->records('/v1/batch', 'identify'));
    }
}
