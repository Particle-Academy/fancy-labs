import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
import { takeCoverage } from 'node:v8';

const job = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const require = createRequire(path.join(job.fixture.dir, 'package.json'));
const { default: Stripe } = await import(pathToFileURL(require.resolve('stripe')));
const { createCatalog, toMinorUnits, currencyExponent } = await import(pathToFileURL(require.resolve('@particle-academy/fancy-catalog')));
const address = new URL(job.endpoint);
if (address.hostname !== '127.0.0.1' || address.protocol !== 'http:') throw new Error('Only the owned loopback Stripe endpoint is allowed.');
const stripe = new Stripe('sk_test_loopback_only', { host: address.hostname, port: Number(address.port), protocol: 'http', maxNetworkRetries: 0, timeout: job.bounds.http_timeout_ms });
const phase = name => fs.writeFileSync(path.join(job.run_dir, 'phase.json'), JSON.stringify(name));
const capture = { money: { usd: toMinorUnits('19.99', currencyExponent('USD')), jpy: toMinorUnits('1000', currencyExponent('JPY')), kwd: toMinorUnits('1.005', currencyExponent('KWD')), precision_refused: false } };
try { toMinorUnits('0.005', 2); } catch (error) { capture.money.precision_refused = error.name === 'MoneyPrecisionError'; }
const catalog = createCatalog({ stripe });
const product = await catalog.createProduct({ id: 'local-product', name: 'Example plan' });
const price = await catalog.createPrice({ id: 'local-price', productId: product.id, currency: 'USD', unitAmount: 1999, type: 'recurring', recurringInterval: 'month', recurringIntervalCount: 1, pricingModel: 'flat_recurring', lookupKey: 'example-monthly' });
phase('initial');
await catalog.syncProductAndPrices(product);
capture.price = { initial: price.externalId };
// A database-backed consumer may hydrate bigint as a string. Use that actual
// runtime input; converting it in the host would hide the regression.
price.unitAmount = '1999';
await catalog.prices.save(price);
const reloaded = await catalog.prices.find(price.id);
capture.price.stored_amount = reloaded.unitAmount;
phase('resync');
await catalog.syncPrice(reloaded);
capture.price.resynced = reloaded.externalId;
phase('reprice');
reloaded.unitAmount = 2999;
await catalog.syncPrice(reloaded);
capture.price.replacement = reloaded.externalId;
phase('subscription');
capture.checkout = { subscription: await catalog.getSubscriptionCheckoutUrl(reloaded, { customer: 'cus_example', successUrl: 'https://shop.example.com/success', cancelUrl: 'https://shop.example.com/cancel' }) };
phase('payment-setup');
const single = await catalog.createPrice({ id: 'local-single', productId: product.id, currency: 'USD', unitAmount: 999, type: 'one_time', pricingModel: 'flat_one_time' });
await catalog.syncPrice(single);
phase('payment');
capture.checkout.payment = await catalog.getOneTimeCheckoutUrl(single, { quantity: 2, successUrl: 'https://shop.example.com/success', cancelUrl: 'https://shop.example.com/cancel' });
phase('tiered');
const tiered = await catalog.createPrice({ id: 'local-tiered', productId: product.id, currency: 'USD', unitAmount: null, type: 'one_time', billingScheme: 'tiered', tiersMode: 'graduated', tiers: [{ up_to: 'inf', unit_amount: 80 }] });
await catalog.syncPrice(tiered);
takeCoverage();
fs.writeFileSync(job.consumer_result, JSON.stringify(capture), { flag: 'wx' });
