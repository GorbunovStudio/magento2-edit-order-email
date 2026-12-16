<?php

declare(strict_types=1);

namespace MagePal\EditOrderEmail\Test\Unit\Controller\Adminhtml\Edit;

use Budsies\Sales\Service\OrderEmailEditor;
use Error;
use MagePal\EditOrderEmail\Controller\Adminhtml\Edit\Index;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\State\InputMismatchException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Validator\EmailAddress;
use Magento\Framework\Validation\ValidationException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The request, lock, transaction and response handling of the Edit Email action. The email logic is the
 * OrderEmailEditor's and is stubbed here.
 */
class IndexTest extends TestCase
{
    public function testEditsBetweenLockAndCommitAndReturnsTheEffectiveEmail(): void
    {
        [$response, $trace, $arguments] = $this->runAction(['assign' => true, 'create' => true, 'discoveredId' => 7]);

        self::assertFalse($response['error']);
        self::assertSame('effective@example.com', $response['email']);
        self::assertSame(['lock', 'begin', 'load', 'edit', 'commit', 'unlock'], $trace);
        self::assertSame(['old@example.com', 'new@example.com', true, true, 7, 'admin', null], array_slice($arguments, 1));
    }

    public function testInvalidEmailStopsBeforeAnyLock(): void
    {
        [$response, $trace] = $this->runAction(['invalid' => true]);

        self::assertTrue($response['error']);
        self::assertSame('Invalid Email address.', (string)$response['message']);
        self::assertSame([], $trace);
    }

    public function testValidationReasonsReachTheClientAndRollBack(): void
    {
        $aggregate = new InputException();
        $aggregate->addError(new Phrase('Name is required'));
        $aggregate->addError(new Phrase('Address <invalid>'));
        foreach ([
            [new ValidationException(new Phrase('Order not found or email mismatch.')), 'Order not found'],
            [$aggregate, 'Name is required Address &lt;invalid&gt;'],
            [new AlreadyExistsException(new Phrase('Email already exists')), 'Email already exists'],
            [new InputMismatchException(new Phrase('Email taken')), 'Email taken'],
        ] as [$failure, $message]) {
            [$response, $trace] = $this->runAction(['failure' => $failure]);
            self::assertTrue($response['error']);
            self::assertStringContainsString($message, (string)$response['message']);
            self::assertSame('', $response['email']);
            self::assertSame(['lock', 'begin', 'load', 'edit', 'rollback', 'unlock'], $trace);
        }
    }

    public function testTechnicalFailureAndNestedThrowableRollbackBeforeUnlock(): void
    {
        foreach ([
            new CouldNotSaveException(new Phrase('SQL secret')),
            new AlreadyExistsException(new Phrase('SQL secret'), new RuntimeException('SQL secret')),
            new Error('SQL secret'),
        ] as $failure) {
            [$response, $trace] = $this->runAction(['failure' => $failure, 'nested' => true]);
            self::assertTrue($response['error']);
            self::assertSame('Unable to change the email address.', (string)$response['message']);
            self::assertSame(['lock', 'begin', 'load', 'edit', 'rollback', 'rollback', 'unlock'], $trace);
        }
    }

    public function testCommitFailureRollsBackAndUnlockFailureDoesNotUndoTheCommit(): void
    {
        [$response, $trace] = $this->runAction(['commitFailure' => true]);
        self::assertTrue($response['error']);
        self::assertSame('', $response['email']);
        self::assertSame(['lock', 'begin', 'load', 'edit', 'commit', 'rollback', 'unlock'], $trace);

        [$response, $trace] = $this->runAction(['unlockFailure' => true]);
        self::assertFalse($response['error']);
        self::assertSame(['lock', 'begin', 'load', 'edit', 'commit', 'unlock'], $trace);
    }

    public function testBeginFailureAndLockFailure(): void
    {
        [$response, $trace] = $this->runAction(['beginFailure' => true]);
        self::assertTrue($response['error']);
        self::assertSame(['lock', 'begin', 'unlock'], $trace);

        [$response, $trace] = $this->runAction(['lockFailure' => true]);
        self::assertTrue($response['error']);
        self::assertSame(['lock'], $trace);
    }

    public function testLockTimeout(): void
    {
        [$response, $trace] = $this->runAction(['timeout' => true]);

        self::assertTrue($response['error']);
        self::assertStringContainsString('Please try again.', (string)$response['message']);
        self::assertSame(['lock'], $trace);
    }

    public function testMultipleLocksAreOrderedAndReleasedAfterCommit(): void
    {
        [$response, $trace] = $this->runAction(['orderIds' => [3, 8, 42]]);

        self::assertFalse($response['error']);
        self::assertSame([
            'lock:3', 'lock:8', 'lock:42', 'begin', 'load', 'edit', 'commit', 'unlock:42', 'unlock:8', 'unlock:3',
        ], $trace);
    }

    public function testPeerAcquisitionFailureReleasesTheLocksTaken(): void
    {
        foreach ([['timeoutAt' => 8], ['lockFailureAt' => 8], ['timeoutAt' => 42]] as $failure) {
            [$response, $trace] = $this->runAction($failure + ['orderIds' => [3, 8, 42]]);
            self::assertTrue($response['error']);
            self::assertNotContains('begin', $trace);
            self::assertSame('unlock:3', end($trace));
        }
    }

    public function testUnlockFailureDoesNotPreventRemainingReleases(): void
    {
        [$response, $trace] = $this->runAction(['orderIds' => [3, 8, 42], 'unlockFailureAt' => 8]);

        self::assertFalse($response['error']);
        self::assertSame(['unlock:42', 'unlock:8', 'unlock:3'], array_slice($trace, -3));
    }

    /**
     * @param mixed[] $options
     * @return mixed[]
     * @phpstan-return array{array{error: bool, message: string, email: string, ajaxExpired: bool}, list<string>, list<mixed>}
     */
    private function runAction(array $options): array
    {
        $trace = [];
        $level = 0;
        $arguments = [];
        $post = [
            'order_id' => 42,
            'email' => 'new@example.com',
            'old_email' => 'old@example.com',
            'create_new_customer' => $options['create'] ?? false,
            'assign_to_another_customer' => $options['assign'] ?? false,
        ];
        $request = $this->createStub(Http::class);
        $request->method('getPost')->willReturnCallback(static fn ($key) => $post[$key]);
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::never())->method('dispatch');
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getEventManager')->willReturn($events);
        $response = [];
        $result = $this->createStub(Json::class);
        $result->method('setData')->willReturnCallback(static function ($data) use (&$response, $result) {
            $response = $data;
            return $result;
        });
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($result);
        $order = $this->createStub(Order::class);
        $repository = $this->createStub(OrderRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(static function () use (&$trace, $order) {
            $trace[] = 'load';
            return $order;
        });
        $editor = $this->createStub(OrderEmailEditor::class);
        $editor->method('getAffectedOrderIds')->willReturn([$options['discoveredId'] ?? 7, $options['orderIds'] ?? [42]]);
        $editor->method('edit')->willReturnCallback(static function (...$args) use (&$trace, &$arguments, &$level, $options) {
            $trace[] = 'edit';
            $arguments = $args;
            if (!empty($options['nested'])) {
                ++$level;
            }
            if (isset($options['failure'])) {
                throw $options['failure'];
            }
            return 'effective@example.com';
        });
        $validator = $this->createStub(EmailAddress::class);
        $validator->method('isValid')->willReturn(empty($options['invalid']));
        $user = $this->createStub(User::class);
        $user->method('getUserName')->willReturn('admin');
        $session = $this->createStub(Session::class);
        $session->method('__call')->willReturnCallback(
            static fn (string $method) => $method === 'getUser' ? $user : null
        );
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturnCallback(static function ($name, $timeout) use (&$trace, $options) {
            $id = (int)substr($name, strlen('order_update_'));
            self::assertSame(30, $timeout);
            $trace[] = count($options['orderIds'] ?? []) > 1 ? 'lock:' . $id : 'lock';
            if (!empty($options['lockFailure']) || ($options['lockFailureAt'] ?? null) === $id) {
                throw new RuntimeException('Lock failure');
            }
            return empty($options['timeout']) && ($options['timeoutAt'] ?? null) !== $id;
        });
        $lock->method('unlock')->willReturnCallback(static function ($name) use (&$trace, $options) {
            $id = (int)substr($name, strlen('order_update_'));
            $trace[] = count($options['orderIds'] ?? []) > 1 ? 'unlock:' . $id : 'unlock';
            if (!empty($options['unlockFailure']) || ($options['unlockFailureAt'] ?? null) === $id) {
                throw new RuntimeException();
            }
            return true;
        });
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('getTransactionLevel')->willReturnCallback(static function () use (&$level) {
            return $level;
        });
        $connection->method('beginTransaction')->willReturnCallback(static function () use (
            &$trace,
            &$level,
            $connection,
            $options
        ) {
            $trace[] = 'begin';
            if (!empty($options['beginFailure'])) {
                throw new RuntimeException();
            }
            ++$level;
            return $connection;
        });
        $connection->method('commit')->willReturnCallback(static function () use (
            &$trace,
            &$level,
            $connection,
            $options
        ) {
            $trace[] = 'commit';
            if (!empty($options['commitFailure'])) {
                throw new RuntimeException('Commit failure');
            }
            --$level;
            return $connection;
        });
        $connection->method('rollBack')->willReturnCallback(static function () use (&$trace, &$level, $connection) {
            $trace[] = 'rollback';
            --$level;
            return $connection;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $controller = new Index(
            $context,
            $repository,
            $factory,
            $validator,
            $session,
            $editor,
            $lock,
            $resource,
            new Escaper(),
            $this->createStub(LoggerInterface::class)
        );
        $controller->execute();
        return [$response, $trace, $arguments];
    }
}
