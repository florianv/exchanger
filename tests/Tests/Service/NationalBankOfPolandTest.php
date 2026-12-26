<?php

declare(strict_types=1);

/*
 * This file is part of Exchanger.
 *
 * (c) Florian Voutzinos <florian@voutzinos.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Exchanger\Tests\Service;

use Exchanger\Contract\ExchangeRateQuery as ExchangeRateQueryContract;
use Exchanger\Contract\ExchangeRateService;
use Exchanger\CurrencyPair;
use Exchanger\Exception\Exception;
use Exchanger\Exception\UnsupportedCurrencyPairException;
use Exchanger\Exception\UnsupportedDateException;
use Exchanger\ExchangeRateQuery;
use Exchanger\HistoricalExchangeRateQuery;
use Exchanger\Service\NationalBankOfPoland;
use Exchanger\Tests\FileContents;
use Http\Mock\Client;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

final class NationalBankOfPolandTest extends HttpServiceContractTestCase
{
    private const URL = 'https://api.nbp.pl/api/exchangerates/tables/';

    #[Test]
    public function it_does_not_support_all_queries(): void
    {
        $service = new NationalBankOfPoland(new Client());

        $this->assertTrue($service->supportQuery($this->query('EUR', 'PLN')));
        $this->assertTrue($service->supportQuery($this->query('PLN', 'EUR')));
        $this->assertTrue($service->supportQuery($this->query('pln', 'eur')));
        $this->assertFalse($service->supportQuery($this->query('EUR', 'USD')));
        $this->assertFalse($service->supportQuery($this->query('PLN', 'PLN')));
        $this->assertFalse($service->supportQuery($this->query('PLN', 'pln')));
    }

    #[Test]
    public function it_does_not_support_dates_out_of_range(): void
    {
        $service = new NationalBankOfPoland(new Client());
        $warsaw = new \DateTimeZone('Europe/Warsaw');

        $this->assertTrue($service->supportQuery($this->query('EUR', 'PLN', new \DateTimeImmutable('2002-01-02', $warsaw))));
        $this->assertFalse($service->supportQuery($this->query('EUR', 'PLN', new \DateTimeImmutable('2002-01-01 23:59:59', $warsaw))));
        $this->assertTrue($service->supportQuery($this->query('EUR', 'PLN', new \DateTimeImmutable('today 23:59:59', $warsaw))));
        $this->assertFalse($service->supportQuery($this->query('EUR', 'PLN', new \DateTimeImmutable('tomorrow', $warsaw))));
    }

    #[Test]
    public function it_fetches_a_rate(): void
    {
        $client = $this->client($this->fixture('latest.json'));
        $query = $this->query('EUR', 'PLN');
        $rate = (new NationalBankOfPoland($client))->getExchangeRate($query);

        $this->assertSame(4.4388, $rate->getValue());
        $this->assertSame('2026-12-23', $rate->getDate()->format('Y-m-d'));
        $this->assertSame('national_bank_of_poland', $rate->getProviderName());
        $this->assertSame($query->getCurrencyPair(), $rate->getCurrencyPair());
        $this->assertRequested(['a/?format=json'], $client);
    }

    #[Test]
    public function it_fetches_a_reversed_rate(): void
    {
        $client = $this->client($this->fixture('latest.json'));
        $rate = (new NationalBankOfPoland($client))->getExchangeRate($this->query('PLN', 'EUR'));

        $this->assertSame(1.0 / 4.4388, $rate->getValue());
    }

    #[Test]
    public function it_ignores_the_case_of_the_currency_codes(): void
    {
        $client = $this->client($this->fixture('latest.json'));
        $rate = (new NationalBankOfPoland($client))->getExchangeRate($this->query('pln', 'eur'));

        $this->assertSame(1.0 / 4.4388, $rate->getValue());
    }

    #[Test]
    public function it_falls_back_to_the_table_b(): void
    {
        $client = $this->client($this->fixture('latest.json'), $this->fixture('latest_table_b.json'));
        $rate = (new NationalBankOfPoland($client))->getExchangeRate($this->query('VND', 'PLN'));

        $this->assertSame(0.00015934, $rate->getValue());
        $this->assertSame('2026-12-23', $rate->getDate()->format('Y-m-d'));
        $this->assertRequested(['a/?format=json', 'b/?format=json'], $client);
    }

    #[Test]
    public function it_uses_the_last_table_published_before_the_requested_day(): void
    {
        // 2020-07-18 is a Saturday.
        $client = $this->client($this->fixture('historical.json'));
        $rate = (new NationalBankOfPoland($client))->getExchangeRate($this->query('EUR', 'PLN', new \DateTimeImmutable('2020-07-18')));

        $this->assertSame(4.4827, $rate->getValue());
        $this->assertSame('2020-07-17', $rate->getDate()->format('Y-m-d'));
        $this->assertRequested(['a/2020-07-03/2020-07-18/?format=json'], $client);
    }

    #[Test]
    public function it_fetches_a_reversed_historical_rate(): void
    {
        $client = $this->client($this->fixture('historical.json'));
        $rate = (new NationalBankOfPoland($client))->getExchangeRate($this->query('PLN', 'EUR', new \DateTimeImmutable('2020-07-18')));

        $this->assertSame(1.0 / 4.4827, $rate->getValue());
    }

    #[Test]
    #[DataProvider('provideTableAResponsesWithoutTheCurrency')]
    public function it_fetches_a_historical_rate_from_the_weekly_table_b(int $statusCode, string $body): void
    {
        $client = $this->client(new Response($statusCode, [], $body), $this->fixture('historical_table_b.json'));
        $rate = (new NationalBankOfPoland($client))->getExchangeRate($this->query('VND', 'PLN', new \DateTimeImmutable('2026-12-22')));

        $this->assertSame(0.00015987, $rate->getValue());
        $this->assertSame('2026-12-16', $rate->getDate()->format('Y-m-d'));
        $this->assertRequested(['a/2026-12-07/2026-12-22/?format=json', 'b/2026-12-07/2026-12-22/?format=json'], $client);
    }

    public static function provideTableAResponsesWithoutTheCurrency(): iterable
    {
        yield 'currency not listed' => [200, FileContents::read(__DIR__ . '/../../Fixtures/Service/NationalBankOfPoland/historical.json')];
        yield 'no table in the range' => [404, ''];
        yield 'currency listed only in an older table' => [
            200,
            '[{"effectiveDate":"2026-12-17","rates":[{"code":"VND","mid":9}]},{"effectiveDate":"2026-12-18","rates":[]}]',
        ];
    }

    #[Test]
    public function it_does_not_request_days_before_the_first_table(): void
    {
        $client = $this->client($this->fixture('historical.json'));
        (new NationalBankOfPoland($client))->getExchangeRate($this->query('EUR', 'PLN', new \DateTimeImmutable('2002-01-05')));

        $this->assertRequested(['a/2002-01-02/2002-01-05/?format=json'], $client);
    }

    #[Test]
    #[DataProvider('provideDates')]
    public function it_throws_an_exception_when_no_table_lists_the_currency(?\DateTimeInterface $date): void
    {
        $client = $this->client($this->fixture('latest.json'), $this->fixture('latest_table_b.json'));

        $this->expectException(UnsupportedCurrencyPairException::class);

        (new NationalBankOfPoland($client))->getExchangeRate($this->query('XXX', 'PLN', $date));
    }

    #[Test]
    #[DataProvider('provideDates')]
    public function it_throws_an_exception_when_the_pair_has_no_pln_side(?\DateTimeInterface $date): void
    {
        $this->expectException(UnsupportedCurrencyPairException::class);

        (new NationalBankOfPoland(new Client()))->getExchangeRate($this->query('EUR', 'USD', $date));
    }

    public static function provideDates(): iterable
    {
        yield 'latest' => [null];
        yield 'historical' => [new \DateTimeImmutable('2020-07-15')];
    }

    #[Test]
    public function it_throws_an_exception_when_no_table_was_published(): void
    {
        $client = $this->client(new Response(404), new Response(404));

        $this->expectException(UnsupportedDateException::class);

        (new NationalBankOfPoland($client))->getExchangeRate($this->query('EUR', 'PLN', new \DateTimeImmutable('2020-07-15')));
    }

    #[Test]
    public function it_throws_an_exception_when_the_api_rejects_the_date(): void
    {
        $client = $this->client(new Response(400));

        $this->expectException(UnsupportedDateException::class);

        (new NationalBankOfPoland($client))->getExchangeRate($this->query('EUR', 'PLN', new \DateTimeImmutable('2020-07-15')));
    }

    #[Test]
    #[DataProvider('provideHttpErrors')]
    public function it_reports_http_errors_of_historical_queries_as_service_errors(int $statusCode, string $body): void
    {
        $client = $this->client(new Response($statusCode, [], $body));

        $this->expectExceptionObject(new Exception('Failed with HTTP response code ' . $statusCode));

        (new NationalBankOfPoland($client))->getExchangeRate($this->query('EUR', 'PLN', new \DateTimeImmutable('2020-07-15')));
    }

    #[Test]
    #[DataProvider('provideInvalidTables')]
    public function it_throws_an_exception_when_the_table_is_invalid(string $body, string $message): void
    {
        $client = $this->client(new Response(200, [], $body));

        $this->expectExceptionObject(new Exception($message));

        (new NationalBankOfPoland($client))->getExchangeRate($this->query('EUR', 'PLN'));
    }

    public static function provideInvalidTables(): iterable
    {
        $malformed = 'The response of the National Bank of Poland is malformed.';
        $invalidRate = 'The response of the National Bank of Poland has an invalid rate for EUR.';

        yield 'no tables' => ['[]', $malformed];
        yield 'no rates' => ['[{"effectiveDate":"2026-12-23"}]', $malformed];
        yield 'no date' => ['[{"rates":[{"code":"EUR","mid":4.4388}]}]', $malformed];
        yield 'invalid date' => ['[{"effectiveDate":"x","rates":[{"code":"EUR","mid":4.4388}]}]', $invalidRate];
        yield 'no mid' => ['[{"effectiveDate":"2026-12-23","rates":[{"code":"EUR"}]}]', $invalidRate];
        yield 'zero mid' => ['[{"effectiveDate":"2026-12-23","rates":[{"code":"EUR","mid":0}]}]', $invalidRate];
    }

    #[Test]
    public function it_has_a_name(): void
    {
        $this->assertSame('national_bank_of_poland', (new NationalBankOfPoland(new Client()))->getName());
    }

    #[\Override]
    protected function createService(ClientInterface $httpClient, array $options): ExchangeRateService
    {
        return new NationalBankOfPoland($httpClient, null, $options);
    }

    #[\Override]
    protected function validOptions(): array
    {
        return [];
    }

    #[\Override]
    protected function requiredOptions(): array
    {
        return [];
    }

    #[\Override]
    protected function supportedQuery(): ExchangeRateQueryContract
    {
        return $this->query('EUR', 'PLN');
    }

    #[\Override]
    protected function successfulResponseBody(): string
    {
        return $this->fixture('latest.json')->getBody()->__toString();
    }

    private function query(string $base, string $quote, ?\DateTimeInterface $date = null): ExchangeRateQueryContract
    {
        $pair = new CurrencyPair($base, $quote);

        return null === $date ? new ExchangeRateQuery($pair) : new HistoricalExchangeRateQuery($pair, $date);
    }

    private function fixture(string $name): Response
    {
        return new Response(200, [], FileContents::read(__DIR__ . '/../../Fixtures/Service/NationalBankOfPoland/' . $name));
    }

    private function client(Response ...$responses): Client
    {
        $client = new Client();

        foreach ($responses as $response) {
            $client->addResponse($response);
        }

        return $client;
    }

    /**
     * @param list<string> $paths
     */
    private function assertRequested(array $paths, Client $client): void
    {
        $this->assertSame(
            array_map(static fn(string $path): string => self::URL . $path, $paths),
            array_map(static fn(RequestInterface $request): string => (string) $request->getUri(), $client->getRequests()),
        );
    }
}
