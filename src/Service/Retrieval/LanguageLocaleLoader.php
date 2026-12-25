<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\Language\LanguageEntity;

/** Locale codes of languages (association "locale", field "code"; 6.6 and 6.7), in one query. */
final class LanguageLocaleLoader
{
    public function __construct(
        private readonly EntityRepository $languageRepository,
    ) {
    }

    /**
     * @param list<string> $languageIds hex ids
     *
     * @return array<string, string> language id => locale code (e.g. "en-GB"); unknown ids are missing
     */
    public function codes(array $languageIds, Context $context): array
    {
        if ($languageIds === []) {
            return [];
        }

        $criteria = new Criteria(array_values(array_unique($languageIds)));
        $criteria->addAssociation('locale');

        $codes = [];
        foreach ($this->languageRepository->search($criteria, $context)->getEntities() as $language) {
            $locale = $language instanceof LanguageEntity ? $language->getLocale() : null;
            if ($locale !== null) {
                $codes[$language->getUniqueIdentifier()] = $locale->getCode();
            }
        }

        return $codes;
    }
}
