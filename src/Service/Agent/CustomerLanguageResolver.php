<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Language of the customer: locale code of the context language and its name translated into that
 * language (locale.name, a TranslatedField read in the context language with fallback, 6.6 and 6.7).
 * Without a translated locale name the plain language.name is used, like the storefront language
 * switcher.
 */
final readonly class CustomerLanguageResolver
{
    public function __construct(
        private EntityRepository $languageRepository,
    ) {
    }

    public function resolve(SalesChannelContext $context): CustomerLanguage
    {
        $criteria = new Criteria([$context->getLanguageId()]);
        $criteria->addAssociation('locale');

        $language = $this->languageRepository->search($criteria, $context->getContext())->first();
        $locale = $language instanceof LanguageEntity ? $language->getLocale() : null;
        if (!$language instanceof LanguageEntity || $locale === null) {
            throw new \DomainException('Customer language or its locale not found');
        }

        $name = $locale->getTranslation('name');

        return new CustomerLanguage(
            $locale->getCode(),
            \is_string($name) && trim($name) !== '' ? $name : $language->getName(),
        );
    }
}
