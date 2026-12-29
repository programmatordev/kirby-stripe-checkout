<?php

declare(strict_types=1);

// A separate PHP process is necessary to exercise Kirby's actual file lock.
// Token data travels through stdin rather than command-line arguments/logs.
use Kirby\Session\Sessions;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutator;
use ProgrammatorDev\StripeCheckout\Cart\Internal\KirbySessionCartStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestNormalizer;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @var array{root: string, token: string} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$sessions = Sessions::factory($input['root'], [
    'mode' => 'manual',
    'gcInterval' => false,
]);
$session = $sessions->find($input['token']);
$cartStore = new KirbySessionCartStore($session, static fn(): string => bin2hex(random_bytes(8)));
$cartMutator = new CartMutator($cartStore, static fn(): string => bin2hex(random_bytes(8)));
$productRequestNormalizer = new ProductRequestNormalizer(static fn(string $reference): Product => new Product(
    $reference,
    'Shirt',
    false,
    new StripePriceReference('price_fixture'),
));
$session->commit();
// Signal initialization separately; the parent sends "go" while holding the session lock,
// so this add must wait and then reload the parent's committed state.
fwrite(STDOUT, "ready\n");
fgets(STDIN);
$result = $cartMutator->add(new ProductRequest('shirt', 3), $productRequestNormalizer);
fwrite(STDOUT, $result->entries()[0]->request()->quantity() . "\n");
