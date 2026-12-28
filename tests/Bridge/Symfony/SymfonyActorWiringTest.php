<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony;

use Closure;
use Dapr\Actors\Actor;
use Dapr\Actors\ObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use Dapr\Tests\Fixtures\Symfony\SymfonyBridgeKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class SymfonyMailer
{
    public function __construct(public readonly string $origin) {}
}

final class SymfonyUnregisteredAuditLog {}

final class SymfonyMailingActor extends Actor
{
    public function __construct(
        string $id,
        public readonly SymfonyMailer $mailer,
        public readonly ?SymfonyUnregisteredAuditLog $auditLog = null,
        SymfonyUnregisteredAuditLog ...$unused,
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'MailingActor';
    }
}

final class SymfonyMissingDependencyActor extends Actor
{
    public function __construct(string $id, SymfonyUnregisteredAuditLog $auditLog)
    {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'MissingDependency';
    }
}

final class SymfonyObjectFactoryDecorator implements ObjectFactory
{
    public function __construct(private readonly ObjectFactory $inner) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        if ($class === SymfonyMissingDependencyActor::class) {
            $parameters['auditLog'] = new SymfonyUnregisteredAuditLog();
        }

        return $this->inner->make($class, $parameters);
    }
}

/**
 * Actors get services through their constructors. Only a dumped container enforces private services and drops the references
 * that it ignores, so these tests boot a kernel.
 */
class SymfonyActorWiringTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    private ?SymfonyBridgeKernel $kernel = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->kernel?->cleanUp();
        $this->kernel = null;
    }

    public function testPrivateDependenciesStayReachableAndPrivate(): void
    {
        $factory = $this->factory(SymfonyMailingActor::class, static function (ContainerBuilder $container): void {
            // No other service refers to it: only the actor locator can reach it.
            $container->register(SymfonyMailer::class, SymfonyMailer::class)->addArgument('symfony-container');
        });
        self::assertFalse($this->kernel?->getContainer()->has(SymfonyMailer::class));

        $actor = $factory->make(SymfonyMailingActor::class, ['id' => 'actor-1']);

        self::assertSame('symfony-container', $actor->mailer->origin);
        self::assertSame('actor-1', $actor->getId());
        self::assertNull($actor->auditLog, 'An optional dependency that no service provides keeps its default');
    }

    public function testMissingRequiredDependencyFailsAtContainerBuild(): void
    {
        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage('$auditLog');

        $this->factory(SymfonyMissingDependencyActor::class);
    }

    public function testDecoratedObjectFactoryAliasCanProvideMissingDependencies(): void
    {
        $factory = $this->factory(SymfonyMissingDependencyActor::class, static function (ContainerBuilder $container): void {
            $container
                ->register('test.factory_decorator', SymfonyObjectFactoryDecorator::class)
                ->setDecoratedService(ObjectFactory::class)
                ->setArguments([new Reference('test.factory_decorator.inner')]);
        });

        self::assertInstanceOf(SymfonyObjectFactoryDecorator::class, $factory);
        self::assertSame('decorated', $factory->make(SymfonyMissingDependencyActor::class, ['id' => 'decorated'])->getId());
    }

    /**
     * @param class-string<Actor> $actor
     * @param (Closure(ContainerBuilder): void)|null $services
     */
    private function factory(string $actor, ?Closure $services = null): ObjectFactory
    {
        $this->kernel = new SymfonyBridgeKernel(
            ['actors' => [['class' => $actor]]],
            static function (ContainerBuilder $container) use ($services): void {
                $services?->__invoke($container);
                $container->setAlias('test.object_factory', ObjectFactory::class)->setPublic(true);
            },
            debug: false,
        );
        $this->kernel->boot();

        return $this->kernel->getContainer()->get('test.object_factory');
    }
}
