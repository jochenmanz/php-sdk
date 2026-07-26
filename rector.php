<?php

declare(strict_types=1);

use Dapr\Actors\IActor;
use Dapr\State\IManageState;
use Rector\Renaming\Rector\MethodCall\RenameMethodRector;
use Rector\Renaming\ValueObject\MethodCallRename;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
    )
    ->withConfiguredRule(RenameMethodRector::class, [
        new MethodCallRename(IActor::class, 'create_reminder', 'createReminder'),
        new MethodCallRename(IActor::class, 'get_reminder', 'getReminder'),
        new MethodCallRename(IActor::class, 'delete_reminder', 'deleteReminder'),
        new MethodCallRename(IActor::class, 'create_timer', 'createTimer'),
        new MethodCallRename(IActor::class, 'delete_timer', 'deleteTimer'),
        new MethodCallRename(IManageState::class, 'save_state', 'saveState'),
        new MethodCallRename(IManageState::class, 'load_state', 'getState'),
        new MethodCallRename(IManageState::class, 'delete_keys', 'deleteKeys'),
        new MethodCallRename(IManageState::class, 'save_object', 'saveObject'),
        new MethodCallRename(IManageState::class, 'load_object', 'loadObject'),
    ]);
