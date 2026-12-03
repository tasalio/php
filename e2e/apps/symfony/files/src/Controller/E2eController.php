<?php

namespace App\Controller;

use App\Message\E2eMessage;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tasalio\Client;

#[AsController]
final class E2eController
{
    public function __construct(private readonly TokenStorageInterface $tokens)
    {
    }

    #[Route('/e2e/users/{id}')]
    public function user(string $id, Client $tasalio, LoggerInterface $logger, Connection $db, HttpClientInterface $http, MessageBusInterface $bus): Response
    {
        $this->signIn();
        $tasalio->track('e2e_viewed', ['id' => $id]);
        $logger->info('e2e log line', ['id' => $id]);
        $db->fetchOne('select 1 where 1 = ?', [1]);
        $http->request('GET', $_SERVER['E2E_DOWNSTREAM'])->getStatusCode();
        $bus->dispatch(new E2eMessage($id));

        return new Response('ok');
    }

    #[Route('/e2e/boom')]
    public function boom(): Response
    {
        $this->signIn();

        throw new \RuntimeException('e2e boom');
    }

    private function signIn(): void
    {
        $this->tokens->setToken(new UsernamePasswordToken(new InMemoryUser('e2e-user', null), 'main'));
    }
}
