<?php
declare(strict_types=1);

namespace Genaker\PgFlatIndex\Test\Unit\Model;

use Genaker\PgFlatIndex\Model\State;
use Genaker\PgFlatIndex\Model\Storage;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use PHPUnit\Framework\TestCase;

class StateTest extends TestCase
{
    public function testAsksTheDatabaseOnceForAPageAndAgainForTheNextRequest(): void
    {
        $storage = $this->storage();
        $storage->expects($this->exactly(2))->method('isCurrent')->willReturnOnConsecutiveCalls(true, false);
        $state = new State($this->config(true), $storage);

        $this->assertTrue($state->isAvailable());
        $this->assertTrue($state->isAvailable());
        $this->assertInstanceOf(ResetAfterRequestInterface::class, $state);
        $state->_resetState();
        $this->assertFalse($state->isAvailable());
    }

    public function testLooksAsNewAfterARequest(): void
    {
        $storage = $this->storage();
        $storage->method('isCurrent')->willReturn(true);
        $config = $this->config(true);
        $state = new State($config, $storage);
        $state->isAvailable();
        $state->_resetState();

        $this->assertEquals(new State($config, $storage), $state);
    }

    public function testDoesNotAskTheDatabaseWhenSwitchedOff(): void
    {
        $storage = $this->storage();
        $storage->expects($this->never())->method('isCurrent');

        $this->assertFalse((new State($this->config(false), $storage))->isAvailable());
    }

    private function storage(): Storage
    {
        $storage = $this->createMock(Storage::class);
        $storage->method('isSupported')->willReturn(true);
        return $storage;
    }

    private function config(bool $enabled): ScopeConfigInterface
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->with(State::PATH)->willReturn($enabled);
        return $config;
    }
}
