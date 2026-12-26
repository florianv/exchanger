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

namespace Exchanger\Service;

use Exchanger\Contract\CurrencyPair;
use Exchanger\Contract\ExchangeRate;
use Exchanger\Contract\ExchangeRateQuery;
use Exchanger\Contract\HistoricalExchangeRateQuery;
use Exchanger\Exception\Exception;
use Exchanger\Exception\UnsupportedCurrencyPairException;
use Exchanger\Exception\UnsupportedDateException;
use Exchanger\StringUtil;

/**
 * National Bank of Poland (NBP) Service.
 *
 * Uses the average (mid) rates of the NBP Web API (https://api.nbp.pl), quoted in PLN per one
 * unit of the foreign currency. Table A (major currencies, published on working days) is searched
 * first, then table B (other currencies, published weekly).
 *
 * A historical query returns the rate of the last table published on or before the requested day,
 * so the date of the rate can be earlier than the requested one.
 */
final class NationalBankOfPoland extends HttpService
{
    use SupportsHistoricalQueries;

    private const URL = 'https://api.nbp.pl/api/exchangerates/tables/%s/?format=json';

    private const HISTORICAL_URL = 'https://api.nbp.pl/api/exchangerates/tables/%s/%s/%s/?format=json';

    private const TABLES = ['a', 'b'];

    /**
     * The first day for which the service publishes rates.
     */
    private const EARLIEST_DATE = '2002-01-02';

    /**
     * How far back to look for the last published table. Table B is weekly, so this leaves room for holidays.
     */
    private const LOOKBACK = '-15 days';

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function supportQuery(ExchangeRateQuery $exchangeQuery): bool
    {
        return $this->supportCurrencyPair($exchangeQuery->getCurrencyPair())
            && (!$exchangeQuery instanceof HistoricalExchangeRateQuery || $this->supportDate($exchangeQuery->getDate()));
    }

    /**
     * {@inheritdoc}
     *
     * @throws Exception
     * @throws UnsupportedCurrencyPairException
     */
    #[\Override]
    protected function getLatestExchangeRate(ExchangeRateQuery $exchangeQuery): ExchangeRate
    {
        $currencyPair = $exchangeQuery->getCurrencyPair();

        if (!$this->supportCurrencyPair($currencyPair)) {
            throw new UnsupportedCurrencyPairException($currencyPair, $this);
        }

        foreach (self::TABLES as $table) {
            $response = $this->getResponse(sprintf(self::URL, $table));

            if (200 !== $response->getStatusCode()) {
                throw $this->createHttpException($response->getStatusCode());
            }

            $rate = $this->findRate($currencyPair, $response->getBody()->__toString());

            if (null !== $rate) {
                return $rate;
            }
        }

        throw new UnsupportedCurrencyPairException($currencyPair, $this);
    }

    /**
     * {@inheritdoc}
     *
     * @throws Exception
     * @throws UnsupportedCurrencyPairException
     * @throws UnsupportedDateException
     */
    #[\Override]
    protected function getHistoricalExchangeRate(HistoricalExchangeRateQuery $exchangeQuery): ExchangeRate
    {
        $currencyPair = $exchangeQuery->getCurrencyPair();
        $date = $exchangeQuery->getDate();

        if (!$this->supportCurrencyPair($currencyPair)) {
            throw new UnsupportedCurrencyPairException($currencyPair, $this);
        }

        if (!$this->supportDate($date)) {
            throw new UnsupportedDateException($date, $this);
        }

        $to = $date->format('Y-m-d');
        // The API rejects ranges starting before its first table.
        $from = max(self::EARLIEST_DATE, (new \DateTimeImmutable($to))->modify(self::LOOKBACK)->format('Y-m-d'));
        $isTableMissing = false;

        foreach (self::TABLES as $table) {
            $response = $this->getResponse(sprintf(self::HISTORICAL_URL, $table, $from, $to));
            $statusCode = $response->getStatusCode();

            if (400 === $statusCode) {
                throw new UnsupportedDateException($date, $this);
            }

            // No table was published in the range, the currency may still be in the other one.
            if (404 === $statusCode) {
                $isTableMissing = true;

                continue;
            }

            if (200 !== $statusCode) {
                throw $this->createHttpException($statusCode);
            }

            $rate = $this->findRate($currencyPair, $response->getBody()->__toString());

            if (null !== $rate) {
                return $rate;
            }
        }

        throw $isTableMissing
            ? new UnsupportedDateException($date, $this)
            : new UnsupportedCurrencyPairException($currencyPair, $this);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getName(): string
    {
        return 'national_bank_of_poland';
    }

    /**
     * Tells if exactly one side of the pair is PLN.
     */
    private function supportCurrencyPair(CurrencyPair $currencyPair): bool
    {
        return ('PLN' === strtoupper($currencyPair->getBaseCurrency())) !== ('PLN' === strtoupper($currencyPair->getQuoteCurrency()));
    }

    /**
     * Tells if the calendar day is between the first published table and today in Poland.
     */
    private function supportDate(\DateTimeInterface $date): bool
    {
        $day = $date->format('Y-m-d');
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Warsaw')))->format('Y-m-d');

        return $day >= self::EARLIEST_DATE && $day <= $today;
    }

    /**
     * Finds the rate in the last table of the response, null when the table does not list the currency.
     *
     * @throws Exception
     */
    private function findRate(CurrencyPair $currencyPair, string $content): ?ExchangeRate
    {
        $tables = StringUtil::jsonToArray($content);
        // Tables are sorted by date. Older ones are ignored, as they can list a currency which was since removed.
        $table = end($tables);

        if (!\is_array($table) || !\is_array($table['rates'] ?? null) || !\is_string($table['effectiveDate'] ?? null)) {
            throw new Exception('The response of the National Bank of Poland is malformed.');
        }

        $isInverted = 'PLN' === strtoupper($currencyPair->getBaseCurrency());
        $currency = strtoupper($isInverted ? $currencyPair->getQuoteCurrency() : $currencyPair->getBaseCurrency());

        /** @var mixed $entry */
        foreach ($table['rates'] as $entry) {
            if (!\is_array($entry) || $currency !== ($entry['code'] ?? null)) {
                continue;
            }

            $mid = $entry['mid'] ?? null;
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $table['effectiveDate']);

            if (!is_numeric($mid) || (float) $mid <= 0.0 || false === $date) {
                throw new Exception(sprintf('The response of the National Bank of Poland has an invalid rate for %s.', $currency));
            }

            return $this->createRate($currencyPair, $isInverted ? 1.0 / (float) $mid : (float) $mid, $date);
        }

        return null;
    }

    private function createHttpException(int $statusCode): Exception
    {
        return new Exception(sprintf('Failed with HTTP response code %d', $statusCode));
    }
}
