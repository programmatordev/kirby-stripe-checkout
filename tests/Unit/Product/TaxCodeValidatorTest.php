<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Product;

use Kirby\Cache\Cache;
use Kirby\Cache\MemoryCache;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Internal\TaxCodeValidator;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\TaxCodeCatalogue;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use ProgrammatorDev\StripeCheckout\Tax\TaxErrorCode;

final class TaxCodeValidatorTest extends TestCase
{
    public function testRepeatedAndDistinctClassificationsShareOneLastGoodSnapshot(): void
    {
        $cache = $this->createMock(Cache::class);
        $cache->expects($this->once())->method('get')->with('test')->willReturn([
            ...$this->snapshot(),
            'failedAt' => time(),
        ]);
        $validator = new TaxCodeValidator(new TaxCodeCatalogue($cache, null, 'test'));

        for ($index = 0; $index < 50; $index++) {
            $validator->validate(new TaxCode('txcd_first'));
            $validator->validate(new TaxCode('txcd_second'));
        }

        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage(TaxErrorCode::CODE_INVALID);
        $validator->validate(new TaxCode('txcd_unknown'));
    }

    public function testOmittedClassificationDoesNotReadTheCache(): void
    {
        $cache = $this->createMock(Cache::class);
        $cache->expects($this->never())->method('get');
        $catalogue = new TaxCodeCatalogue($cache, null, 'test');
        (new TaxCodeValidator($catalogue))->validate(null);
    }

    public function testLaterOperationsReadAnUpdatedSnapshot(): void
    {
        $cache = new MemoryCache();
        $cache->set('test', $this->snapshot());
        $catalogue = new TaxCodeCatalogue($cache, null, 'test');
        $validator = new TaxCodeValidator($catalogue);
        $code = new TaxCode('txcd_first');
        $validator->validate($code);
        $cache->set('test', [...$this->snapshot(), 'items' => []]);
        $validator->validate($code);

        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage(TaxErrorCode::CODE_INVALID);
        (new TaxCodeValidator($catalogue))->validate($code);
    }

    /** @return array{items: list<array{id: string, name: string, description: string, requiresPerformanceLocation: bool}>, refreshedAt: int, failedAt: null} */
    private function snapshot(): array
    {
        return [
            'items' => [
                [
                    'id' => 'txcd_first',
                    'name' => 'First',
                    'description' => 'First classification',
                    'requiresPerformanceLocation' => false,
                ],
                [
                    'id' => 'txcd_second',
                    'name' => 'Second',
                    'description' => 'Second classification',
                    'requiresPerformanceLocation' => false,
                ],
            ],
            'refreshedAt' => time(),
            'failedAt' => null,
        ];
    }
}
