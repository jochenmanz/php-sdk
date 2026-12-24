<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ConstructorObjectFactory;
use Dapr\Actors\ObjectFactory;
use Dapr\Actors\Timer;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Bridge\Symfony\DaprBundle;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Exceptions\ObjectCreationFailed;
use DateInterval;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

final class SymfonyMailer
{
    public function __construct(public readonly string $origin) {}
}

final class SymfonyUnregisteredAuditLog {}

final class SymfonyTimerState
{
    /** @var list<string> */
    public array $runs = [];
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface SymfonyTimerActorApi
{
    public function run(): string;
}

final class SymfonyTimerActor extends Actor implements SymfonyTimerActorApi
{
    #[\Override]
    public function getType(): string
    {
        return 'SymfonyTimerDeclared';
    }

    #[\Override]
    public function onActivation(): void
    {
        $this->createTimer(new Timer('tick', new DateInterval('PT1S'), new DateInterval('PT1M'), 'run'));
    }

    public function run(): string
    {
        $this->state(SymfonyTimerState::class)->runs[] = 'ran';

        return 'ran';
    }
}

final class SymfonyRecordingTransport implements SidecarTransport
{
    /** @var list<array{string, string}> */
    public static array $requests = [];

    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        self::$requests[] = [$method, $path];

        return Create::promiseFor(new Response(204));
    }
}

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
 * Compiles and dumps a real Symfony container through DaprBundle, as a kernel does, and builds actors with the
 * resulting factory. Only a dumped container enforces private services and drops the references it ignores.
 */
class SymfonyActorWiringTest extends TestCase
{
    private static ContainerInterface $container;

    public static function setUpBeforeClass(): void
    {
        $builder = self::buildContainer([
            ['class' => SymfonyMailingActor::class],
            ['class' => SymfonyTimerActor::class, 'type' => 'SymfonyTimerAlias'],
        ]);

        // Runs after the extension's services are merged and before autowiring, so every handler gets the recorder.
        $builder->addCompilerPass(new class implements CompilerPassInterface {
            #[\Override]
            public function process(ContainerBuilder $container): void
            {
                $container->register('test.transport', SymfonyRecordingTransport::class);
                $container->setAlias(SidecarTransport::class, 'test.transport');
            }
        });
        $builder->setAlias('test.app_handler', DaprAppHandler::class)->setPublic(true);

        // Private and referenced by no other service: only the actor locator can reach it.
        $builder->register(SymfonyMailer::class, SymfonyMailer::class)->addArgument('symfony-container');

        $builder->setAlias('test.object_factory', ObjectFactory::class)->setPublic(true);
        $builder->compile();

        $class = 'DaprWiringTestContainer';
        $file = tempnam(sys_get_temp_dir(), 'dapr-wiring-');
        file_put_contents($file, (new PhpDumper($builder))->dump(['class' => $class]));
        require_once $file;
        unlink($file);

        self::$container = new $class();
    }

    public function testPrivateDependenciesStayReachableAndPrivate(): void
    {
        self::assertFalse(self::$container->has(SymfonyMailer::class));

        $actor = $this->makeActor('actor-1');

        self::assertSame('symfony-container', $actor->mailer->origin);
        self::assertSame('actor-1', $actor->getId());
    }

    public function testOptionalDependencyMissingFromTheContainerFallsBackToItsDefault(): void
    {
        $actor = $this->makeActor('actor-3');

        self::assertNull($actor->auditLog);
    }

    public function testMissingRequiredDependencyFailsAtContainerBuild(): void
    {
        $builder = self::buildContainer([['class' => SymfonyMissingDependencyActor::class]]);

        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage('$auditLog');
        $builder->compile();
    }

    public function testCustomObjectFactoryCanProvideMissingDependencies(): void
    {
        $builder = self::buildContainer([['class' => SymfonyMissingDependencyActor::class]]);
        $builder
            ->register('test.custom_factory', ConstructorObjectFactory::class)
            ->setArguments([[
                SymfonyUnregisteredAuditLog::class => new Definition(SymfonyUnregisteredAuditLog::class),
            ]]);
        $builder->setAlias(ObjectFactory::class, 'test.custom_factory')->setPublic(true);
        $builder->compile();

        $actor = $builder->get(ObjectFactory::class)->make(SymfonyMissingDependencyActor::class, ['id' => 'custom']);
        self::assertSame('custom', $actor->getId());
    }

    public function testDecoratedObjectFactoryAliasCanProvideMissingDependencies(): void
    {
        $builder = self::buildContainer([['class' => SymfonyMissingDependencyActor::class]]);
        $builder
            ->register('test.factory_decorator', SymfonyObjectFactoryDecorator::class)
            ->setDecoratedService(ObjectFactory::class)
            ->setArguments([new Reference('test.factory_decorator.inner')]);
        $builder->setAlias('test.object_factory', ObjectFactory::class)->setPublic(true);
        $builder->compile();

        $factory = $builder->get('test.object_factory');
        self::assertInstanceOf(SymfonyObjectFactoryDecorator::class, $factory);
        self::assertSame('decorated', $factory->make(SymfonyMissingDependencyActor::class, ['id' => 'decorated'])->getId());
    }

    public function testExplicitRuntimeFactoryCanProvideMissingDependencies(): void
    {
        $builder = $this->runtimeWithFactory('test.runtime_factory', new Definition(ConstructorObjectFactory::class, [[
            SymfonyUnregisteredAuditLog::class => new Definition(SymfonyUnregisteredAuditLog::class),
        ]]));
        $builder->setAlias('test.object_factory', ObjectFactory::class)->setPublic(true);
        $builder->compile();

        self::assertInstanceOf(Psr11ObjectFactory::class, $builder->get('test.object_factory'));
        $this->assertRuntimeActivatesActor($builder);
    }

    public function testReplacingTheDefaultFactoryServiceCanProvideMissingDependencies(): void
    {
        $builder = $this->runtimeWithFactory(Psr11ObjectFactory::class, new Definition(ConstructorObjectFactory::class, [[
            SymfonyUnregisteredAuditLog::class => new Definition(SymfonyUnregisteredAuditLog::class),
        ]]));
        $builder->compile();

        $this->assertRuntimeActivatesActor($builder);
    }

    public function testCustomPsr11LocatorCanProvideRequiredDependency(): void
    {
        $builder = $this->runtimeWithFactory('test.psr11_factory', new Definition(Psr11ObjectFactory::class, [
            new ServiceLocatorArgument([SymfonyUnregisteredAuditLog::class => new Reference('test.audit_log')]),
        ]));
        $builder->register('test.audit_log', SymfonyUnregisteredAuditLog::class);
        $builder->compile();

        $this->assertRuntimeActivatesActor($builder);
    }

    public function testCustomPsr11LocatorMustProvideRequiredDependency(): void
    {
        $builder = $this->runtimeWithFactory('test.psr11_factory', new Definition(Psr11ObjectFactory::class, [
            new ServiceLocatorArgument([]),
        ]));
        $builder->register(SymfonyUnregisteredAuditLog::class, SymfonyUnregisteredAuditLog::class);

        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage('$auditLog');
        $builder->compile();
    }

    public function testNullLocatorEntryDoesNotProvideRequiredDependency(): void
    {
        $builder = $this->runtimeWithFactory('test.psr11_factory', new Definition(Psr11ObjectFactory::class, [
            new Definition(\Symfony\Component\DependencyInjection\ServiceLocator::class, [
                [SymfonyUnregisteredAuditLog::class => null],
            ]),
        ]));

        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage('$auditLog');
        $builder->compile();
    }

    private function runtimeWithFactory(string $id, Definition $factory): ContainerBuilder
    {
        $builder = self::buildContainer([['class' => SymfonyMissingDependencyActor::class]]);
        $builder->addCompilerPass(new class ($id, $factory) implements CompilerPassInterface {
            public function __construct(private string $id, private Definition $factory) {}

            #[\Override]
            public function process(ContainerBuilder $container): void
            {
                $container->setDefinition($this->id, $this->factory);
                $container->getDefinition(ActorRuntime::class)
                    ->setArgument('$factory', new Reference($this->id))
                    ->setPublic(true);
            }
        });

        return $builder;
    }

    private function assertRuntimeActivatesActor(ContainerBuilder $builder): void
    {
        $id = $builder->get(ActorRuntime::class)->resolveActor(
            new ActorReference('runtime', 'SymfonyMissingDependencyActor'),
            static fn(Actor $actor): string => $actor->getId(),
        );
        self::assertSame('runtime', $id);
    }

    public function testExcludedRequiredDependencyFailsAtContainerBuild(): void
    {
        $builder = self::buildContainer([['class' => SymfonyMissingDependencyActor::class]]);
        $builder->register(SymfonyUnregisteredAuditLog::class, SymfonyUnregisteredAuditLog::class)
            ->addTag('container.excluded');

        $this->expectException(ObjectCreationFailed::class);
        $this->expectExceptionMessage('$auditLog');
        $builder->compile();
    }

    /** @param list<array{class: class-string, type?: string}> $actors */
    private static function buildContainer(array $actors): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $bundle = new DaprBundle();
        $builder->setParameter('kernel.debug', false);
        $builder->registerExtension($bundle->getContainerExtension());
        $bundle->build($builder);
        $builder->loadFromExtension('dapr', [
            'actors' => $actors,
        ]);
        $builder->register(LoggerInterface::class, NullLogger::class);

        return $builder;
    }

    public function testAHostedActorCreatesTimersAndSavesStateUnderItsRegisteredAliasAndId(): void
    {
        SymfonyRecordingTransport::$requests = [];

        $response = self::$container->get('test.app_handler')->handle(
            new ServerRequest('PUT', '/actors/SymfonyTimerAlias/sym-1/method/run'),
        );

        self::assertSame('"ran"', (string) $response->getBody());
        self::assertSame(
            [
                ['POST', '/v1.0/actors/SymfonyTimerAlias/sym-1/timers/tick'],
                ['GET', '/v1.0/actors/SymfonyTimerAlias/sym-1/state/runs'],
                ['POST', '/v1.0/actors/SymfonyTimerAlias/sym-1/state'],
            ],
            SymfonyRecordingTransport::$requests,
        );
    }

    private function makeActor(string $id): SymfonyMailingActor
    {
        return self::$container->get('test.object_factory')->make(SymfonyMailingActor::class, ['id' => $id]);
    }
}
