<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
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
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('dana@example.com', null), 'main'));
        $client->track('by_email_only');
        $tokens->setToken(new UsernamePasswordToken(new UuidUser(), 'main'));
        $client->track('signed_in');
        $client->flush();

        self::assertSame([['user_id' => '0190a5c2-7b1e-7c3a-9f00-000000000042', 'device_id' => 'dev-1']], $transport->records('/v1/batch', 'identify'));
        self::assertArrayNotHasKey('user_id', $transport->records('/v1/batch', 'batch')[1]);
    }
}

final class UuidUser implements UserInterface
{
    public function getId(): \Stringable
    {
        return new class implements \Stringable {
            public function __toString(): string
            {
                return '0190a5c2-7b1e-7c3a-9f00-000000000042';
            }
        };
    }

    public function getRoles(): array
    {
        return [];
    }

    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return 'dana@example.com';
    }
}
