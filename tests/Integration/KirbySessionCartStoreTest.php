<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Kirby\Http\Cookie;
use Kirby\Session\Sessions;
use Kirby\Uuid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutationException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutator;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Cart\Internal\KirbySessionCartStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestNormalizer;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use RuntimeException;

final class KirbySessionCartStoreTest extends KirbyTestCase
{
    public function testIndependentRequestsReloadUnderTheLockAndDoNotLoseAdds(): void
    {
        $session = $this->manualSessions()->create();
        $first = new KirbySessionCartStore($session, Uuid::generate(...));
        $initial = $first->read();
        $token = $session->token();
        $this->assertNotNull($token);
        $secondSession = $this->manualSessions()->find($token);
        $second = new KirbySessionCartStore($secondSession, Uuid::generate(...));
        $this->assertSame($initial->revision(), $second->read()->revision());
        $productRequestNormalizer = $this->productRequestNormalizer();
        $this->cartMutator($first)->add(new ProductRequest('shirt', 2), $productRequestNormalizer);
        $merged = $this->cartMutator($second)->add(new ProductRequest('shirt', 3), $productRequestNormalizer);
        $this->assertSame(5, $merged->entries()[0]->request()->quantity());
        $this->assertSame($merged->revision(), $first->read()->revision());
        $this->assertSame($initial->id(), $merged->id());

        try {
            $this->cartMutator($first)->clear($initial->revision());
            $this->fail('Expected a conflict.');
        } catch (CartMutationException) {
            $this->assertSame(5, $second->read()->entries()[0]->request()->quantity());
        }

        $session->destroy();
    }

    #[DataProvider('invalidPayloads')]
    public function testMalformedPayloadResetsOnlyTheCartAndRecordsASafeDiagnostic(mixed $payload): void
    {
        $session = $this->kirby->session();
        $session->data()->set(['other' => 'keep', KirbySessionCartStore::KEY => $payload]);
        $codes = [];
        $cartStore = new KirbySessionCartStore($session, Uuid::generate(...), static function (string $code) use (&$codes): void {
            $codes[] = $code;
        });
        $snapshot = $cartStore->read();
        $this->assertSame([], $snapshot->entries());
        $this->assertSame('keep', $session->data()->get('other'));
        $this->assertSame(['cart.session_reset'], $codes);
        $this->assertSame($snapshot->revision(), $cartStore->read()->revision());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidPayloads(): iterable
    {
        yield 'scalar' => ['private-data'];
        yield 'empty' => [[]];
        $base = ['schema' => 1, 'id' => 'cart', 'revision' => 'revision', 'createdAt' => 1, 'updatedAt' => 1, 'shippingCountry' => null, 'entries' => []];
        yield 'unknown schema' => [array_replace($base, ['schema' => 2])];
        yield 'impossible times' => [array_replace($base, ['updatedAt' => 0])];
        yield 'protected fields' => [array_replace($base, ['entries' => [['id' => 'item', 'request' => ['reference' => 'shirt', 'price' => '1.00']]]])];
        yield 'string quantity' => [array_replace($base, ['entries' => [['id' => 'item', 'request' => ['reference' => 'shirt', 'quantity' => '1']]]])];
        $entry = ['id' => 'item', 'request' => ['reference' => 'shirt']];
        $missingCountry = $base;
        unset($missingCountry['shippingCountry']);
        yield 'missing nullable country' => [$missingCountry];
        yield 'unknown payload field' => [[...$base, 'unexpected' => null]];
        yield 'unknown entry field' => [array_replace($base, ['entries' => [[...$entry, 'unexpected' => null]]])];
        yield 'missing entry request' => [array_replace($base, ['entries' => [['id' => 'item']]])];
        yield 'duplicate entries' => [array_replace($base, ['entries' => [$entry, $entry]])];
    }

    public function testCallbackFailureReleasesTheLockWithoutWritingPartialState(): void
    {
        $session = $this->manualSessions()->create();
        $cartStore = new KirbySessionCartStore($session, Uuid::generate(...));
        $initial = $cartStore->read();

        try {
            $cartStore->mutate(static function (CartSnapshot $current): CartSnapshot {
                throw new RuntimeException('Simulated validation failure');
            });
            $this->fail('Expected failure');
        } catch (RuntimeException) {
            $token = $session->token();
            $this->assertNotNull($token);
            $other = new KirbySessionCartStore($this->manualSessions()->find($token), Uuid::generate(...));
            $this->assertSame($initial->revision(), $other->read()->revision());
        }

        $session->destroy();
    }

    public function testCompareAndClearPreservesNewerOrDifferentCarts(): void
    {
        $cartStore = new KirbySessionCartStore($this->kirby->session(), Uuid::generate(...));
        $cartMutator = $this->cartMutator($cartStore);
        $productRequestNormalizer = $this->productRequestNormalizer();
        $first = $cartMutator->add(new ProductRequest('shirt'), $productRequestNormalizer);
        $second = $cartMutator->add(new ProductRequest('shirt'), $productRequestNormalizer);
        $withShippingCountry = $cartMutator->updateShippingCountry('PT', $second->revision());
        $this->assertSame($withShippingCountry->revision(), $cartMutator->clearIfMatches($first->id(), $first->revision())->revision());
        $this->assertSame($withShippingCountry->revision(), $cartMutator->clearIfMatches('other-cart', $withShippingCountry->revision())->revision());
        $cleared = $cartMutator->clearIfMatches($withShippingCountry->id(), $withShippingCountry->revision());
        $this->assertSame([], $cleared->entries());
        $this->assertNull($cleared->shippingCountry());
        $this->assertSame($second->id(), $cleared->id());
    }

    public function testSeparateBrowserSessionsNeverShareCarts(): void
    {
        $firstSession = $this->manualSessions()->create();
        $secondSession = $this->manualSessions()->create();
        $first = new KirbySessionCartStore($firstSession, Uuid::generate(...));
        $second = new KirbySessionCartStore($secondSession, Uuid::generate(...));
        $this->cartMutator($first)->add(new ProductRequest('shirt'), $this->productRequestNormalizer());
        $this->assertSame([], $second->read()->entries());
        $this->assertNotSame($first->read()->id(), $second->read()->id());
        $firstSession->destroy();
        $secondSession->destroy();
    }

    public function testShippingCountryPersistsAcrossIndependentStoreInstances(): void
    {
        $session = $this->manualSessions()->create();
        $cartStore = new KirbySessionCartStore($session, Uuid::generate(...));
        $initial = $cartStore->read();
        $updated = $this->cartMutator($cartStore)->updateShippingCountry('PT', $initial->revision());
        $payload = $session->data()->get(KirbySessionCartStore::KEY);
        $this->assertIsArray($payload);
        $this->assertSame(1, $payload['schema']);
        $token = $session->token();
        $this->assertNotNull($token);

        $reloaded = new KirbySessionCartStore($this->manualSessions()->find($token), Uuid::generate(...));
        $this->assertSame('PT', $reloaded->read()->shippingCountry());
        $this->assertSame($updated->revision(), $reloaded->read()->revision());
        $session->destroy();
    }

    public function testNestedCartReadDuringProductResolutionKeepsConcurrentAddsSerialized(): void
    {
        $session = $this->manualSessions()->create();
        $cartStore = new KirbySessionCartStore($session, Uuid::generate(...));
        $cartStore->read();
        $process = null;
        $pipes = [];

        try {
            $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/Cart/concurrent-add.php'], [
                0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
            ], $pipes);
            $this->assertIsResource($process);
            fwrite($pipes[0], json_encode(['root' => $this->environment->workspace()->roots()['sessions'], 'token' => $session->token()], JSON_THROW_ON_ERROR) . "\n");
            $this->assertSame("ready\n", $this->readWorkerLine($pipes[1]));
            $productRequestNormalizer = new ProductRequestNormalizer(function (string $reference) use ($session, $pipes): Product {
                // A custom resolver can read the cart through a second store backed by the same Kirby session.
                (new KirbySessionCartStore($session, Uuid::generate(...)))->read();

                fwrite($pipes[0], "go\n");
                $read = [$pipes[1]];
                $write = $except = [];
                // The worker must still wait for the outer add to commit.
                $this->assertSame(0, stream_select($read, $write, $except, 0, 100000));

                return new Product($reference, 'Shirt', false, new StripePriceReference('price_fixture'));
            });
            $this->cartMutator($cartStore)->add(new ProductRequest('shirt', 2), $productRequestNormalizer);
            $this->assertSame("5\n", $this->readWorkerLine($pipes[1]));
            $this->assertSame(5, $cartStore->read()->entries()[0]->request()->quantity());
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);

                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }

                proc_close($process);
            }

            $session->destroy();
        }
    }

    /** @param resource $pipe */
    private function readWorkerLine($pipe): string|false
    {
        $read = [$pipe];
        $write = $except = [];
        $this->assertSame(1, stream_select($read, $write, $except, 5), 'The cart test worker timed out.');

        return fgets($pipe);
    }

    public function testExpiredKirbySessionStartsAnEmptyCart(): void
    {
        $session = $this->manualSessions()->create(['expiryTime' => time() + 2, 'renewable' => false]);
        $cartStore = new KirbySessionCartStore($session, Uuid::generate(...));
        $old = $this->cartMutator($cartStore)->add(new ProductRequest('shirt'), $this->productRequestNormalizer());
        $cookie = 'stripe_cart_expiry_test';
        $token = $session->token();
        $this->assertNotNull($token);
        Cookie::set($cookie, $token);

        try {
            $root = $this->environment->workspace()->roots()['sessions'];
            $beforeExpiry = Sessions::factory($root, [
                'cookieName' => $cookie,
                // Kirby extends a resumed session if the configured duration exceeds its original lifetime.
                'durationNormal' => 1,
                'gcInterval' => false,
            ]);
            $resumed = new KirbySessionCartStore($beforeExpiry->get(), Uuid::generate(...));
            $this->assertSame($old->id(), $resumed->read()->id());
            // Exercise normal expiry without changing signed session files or mocking core internals.
            // Bounded to three seconds.
            sleep(3);
            $automatic = Sessions::factory($root, [
                'cookieName' => $cookie,
                'gcInterval' => false,
            ]);
            $freshSession = $automatic->get();
            $fresh = (new KirbySessionCartStore($freshSession, Uuid::generate(...)))->read();
            $this->assertSame([], $fresh->entries());
            $this->assertNotSame($old->id(), $fresh->id());
            $freshSession->destroy();
        } finally {
            unset($_COOKIE[$cookie]);
        }
    }

    private function cartMutator(KirbySessionCartStore $cartStore): CartMutator
    {
        return new CartMutator($cartStore, Uuid::generate(...));
    }

    private function productRequestNormalizer(): ProductRequestNormalizer
    {
        return new ProductRequestNormalizer(static fn(string $reference): Product => new Product(
            $reference,
            'Shirt',
            false,
            new StripePriceReference('price_fixture'),
        ));
    }
}
