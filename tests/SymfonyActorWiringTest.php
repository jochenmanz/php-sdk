<?php

declare(strict_types=1);

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorState;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\ObjectFactory;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Bridge\Symfony\DependencyInjection\DaprExtension;
use Dapr\Client\Handlers\ActorHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

final class SymfonyMailer
{
    public function __construct(public readonly string $origin) {}
}

final class SymfonyUnregisteredAuditLog {}

final class SymfonyMailingState extends ActorState
{
    public function __construct(
        ActorHandler $actorHandler,
        LoggerInterface $logger,
        private readonly SymfonyMailer $mailer,
        private readonly ?SymfonyUnregisteredAuditLog $auditLog = null,
    ) {
        parent::__construct($actorHandler, $logger);
    }

    // Public properties of a state are persisted state, so dependencies stay private.
    public function mailer(): SymfonyMailer
    {
        return $this->mailer;
    }

    public function auditLog(): ?SymfonyUnregisteredAuditLog
    {
        return $this->auditLog;
    }
}

final class SymfonyMailingActor extends AbstractActor
{
    public function __construct(
        string $id,
        public readonly SymfonyMailingState $state,
        public readonly SymfonyMailer $mailer,
        public readonly ?SymfonyUnregisteredAuditLog $auditLog = null,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'MailingActor';
    }
}

/**
 * Compiles and dumps a real Symfony container through DaprExtension, as a kernel does, and builds actors with the
 * resulting factory. Only a dumped container enforces private services and drops the references it ignores.
 */
class SymfonyActorWiringTest extends TestCase
{
    private static ContainerInterface $container;

    public static function setUpBeforeClass(): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.debug', false);
        $builder->registerExtension(new DaprExtension());
        $builder->loadFromExtension('dapr', [
            'http_port' => '3500',
            'actors' => [['class' => SymfonyMailingActor::class]],
            'actors_config' => ['cache_class' => MemoryCache::class],
        ]);

        $builder->register(LoggerInterface::class, NullLogger::class);
        // Private and referenced by no other service: only the actor locator can reach it.
        $builder->register(SymfonyMailer::class, SymfonyMailer::class)->addArgument('symfony-container');

        $builder->setAlias('test.object_factory', ObjectFactory::class)->setPublic(true);
        $builder->setAlias('test.state_manager', ActorStateManager::class)->setPublic(true);
        $builder->compile();

        $class = 'DaprWiringTestContainer';
        $file = tempnam(sys_get_temp_dir(), 'dapr-wiring-');
        file_put_contents($file, (new PhpDumper($builder))->dump(['class' => $class]));
        require_once $file;
        unlink($file);

        self::$container = new $class();
    }

    public function testActorFactoryIsThePsr11AdapterBackedByTheLocator(): void
    {
        self::assertInstanceOf(Psr11ObjectFactory::class, self::$container->get('test.object_factory'));
    }

    public function testPrivateDependenciesStayReachableAndPrivate(): void
    {
        self::assertFalse(self::$container->has(SymfonyMailer::class));

        $actor = $this->makeActor('actor-1');

        self::assertSame('symfony-container', $actor->mailer->origin);
        self::assertSame('symfony-container', $actor->state->mailer()->origin);
    }

    public function testRuntimeArgumentsAndStatesAreInjectedIntoTheActor(): void
    {
        $actor = $this->makeActor('actor-2');

        self::assertSame('actor-2', $actor->getId());
        self::assertInstanceOf(SymfonyMailingState::class, $actor->state);
    }

    public function testOptionalDependencyMissingFromTheContainerFallsBackToItsDefault(): void
    {
        $actor = $this->makeActor('actor-3');

        self::assertNull($actor->auditLog);
        self::assertNull($actor->state->auditLog());
    }

    private function makeActor(string $id): SymfonyMailingActor
    {
        $stateManager = self::$container->get('test.state_manager');
        $states = $stateManager->resolveStates(SymfonyMailingActor::class, new ActorReference($id, 'MailingActor'));

        return self::$container->get('test.object_factory')->make(SymfonyMailingActor::class, [
            ...$states,
            'id' => $id,
        ]);
    }
}
