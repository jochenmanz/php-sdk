<?php

declare(strict_types=1);


namespace Dapr\Actors\Generators;

use Dapr\Client\DaprClient;
use Dapr\State\FileWriter;
use DI\FactoryInterface;
use JetBrains\PhpStorm\Pure;
use Psr\Container\ContainerInterface;

/**
 * Class CachedGenerator
 *
 * Caches the generated file.
 *
 * @package Dapr\Actors\Generators
 */
class CachedGenerator extends ExistingOnly
{
    protected string $cacheDir;

    public function __construct(string $interface, string $daprType, DaprClient $client)
    {
        parent::__construct($interface, $daprType, $client);
        $this->cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dapr-proxy-cache' . DIRECTORY_SEPARATOR;
    }

    /**
     * Set the cache directory
     *
     * @param string $dir
     */
    public function setCacheDir(string $dir): void
    {
        $this->cacheDir = $dir;
    }

    #[\Override]
    public function getProxy(string $id): object
    {
        if (!class_exists($this->getFullClassName())) {
            $fileGenerator = new FileGenerator($this->interface, $this->daprType, $this->client);
            $file = $fileGenerator->generateFile();
            if (!is_dir($this->cacheDir)) {
                mkdir($this->cacheDir);
            }
            $filename = $this->cacheDir . $this->getShortClassName();
            FileWriter::write($filename, (string) $file);
            require_once $filename;
        }

        return parent::getProxy($id);
    }
}
