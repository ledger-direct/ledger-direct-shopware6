<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Mock\Repositories;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Currency\CurrencyCollection;

class CurrencyRepositoryMock
{
    public function search(Criteria $criteria, Context $context): EntitySearchResult
    {
        return new EntitySearchResult('currency', 0, new CurrencyCollection(), null, $criteria, $context);
    }
}