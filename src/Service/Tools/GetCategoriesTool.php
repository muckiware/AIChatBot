<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Agent tool "get_categories": categories of the sales channel matching a term that the customer can
 * reach in the shop navigation; categories of the shop owner's mapping (AiChatPlugin.config.categoryMapping)
 * first and marked as mapped.
 */
final class GetCategoriesTool implements ToolInterface
{
    public const NAME = 'get_categories';

    public const MAPPING_CONFIG_KEY = 'AiChatPlugin.config.categoryMapping';

    private const PARAMETERS = [
        'type' => 'object',
        'properties' => [
            'term' => ['type' => 'string', 'description' => 'Term from the customer question, e.g. the word the customer used for a kind of product.'],
        ],
        'required' => ['term'],
        'additionalProperties' => false,
    ];

    /** Candidates of the term search per query; hidden branches are filtered afterwards. */
    private const TERM_BATCH_SIZE = 50;

    private const TERM_MAX_BATCHES = 4;

    private readonly ToolArgumentValidator $validator;

    private readonly CategoryNavigationFilter $navigationFilter;

    public function __construct(
        private readonly EntityRepository $categoryRepository,
        private readonly SystemConfigService $systemConfig,
        private readonly LoggerInterface $logger,
    ) {
        $this->validator = new ToolArgumentValidator();
        $this->navigationFilter = new CategoryNavigationFilter($categoryRepository);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Finds product categories of this shop that match a term (for example the word the customer used). '
            . 'Returns category ids that can be passed to search_products and get_facets as category_ids. '
            . 'Entries configured by the shop owner are listed first and marked as mapped.';
    }

    public function parameters(): array
    {
        return self::PARAMETERS;
    }

    public function execute(array $arguments, SalesChannelContext $context): ToolResult
    {
        $error = $this->validator->validate($this->parameters(), $arguments);
        if ($error !== null) {
            return ToolResult::fromError($error);
        }

        try {
            $items = $this->items(trim((string) $arguments['term']), $context);
        } catch (\Throwable $exception) {
            $this->logger->error('AiChat get_categories failed', ['exception' => $exception::class]);

            return ToolResult::fromError('Category search failed');
        }

        $total = \count($items);

        return ToolResult::fromData(['total' => $total, 'items' => $items, 'isEmpty' => $total === 0], $total === 0);
    }

    /**
     * @return list<array{categoryId: string, name: string, parentId: string, parentName: string, mapped: bool}>
     */
    private function items(string $term, SalesChannelContext $context): array
    {
        if ($term === '') {
            return [];
        }

        $categories = [];
        $mapped = [];
        foreach ($this->navigationFilter->reachable($this->mappedCategories($term, $context), $context) as $category) {
            $categories[$category->getId()] = $category;
            $mapped[$category->getId()] = true;
        }
        $categories = \array_slice(array_values($categories), 0, CategoryCriteriaBuilder::LIMIT);
        $categories = [...$categories, ...$this->reachableByTerm($term, $context, $mapped, CategoryCriteriaBuilder::LIMIT - \count($categories))];
        $parentNames = $this->parentNames($categories, $context);

        return array_map(
            static fn (CategoryEntity $category): array => self::item($category, isset($mapped[$category->getId()]), $parentNames),
            $categories
        );
    }

    /**
     * Term matches in name order, loaded in batches until $needed reachable categories (hidden branches
     * dropped, ids in $exclude skipped) are found or the candidates run out (at most TERM_MAX_BATCHES).
     *
     * @param array<string, true> $exclude
     *
     * @return list<CategoryEntity>
     */
    private function reachableByTerm(string $term, SalesChannelContext $context, array $exclude, int $needed): array
    {
        $found = [];
        for ($batch = 0; $batch < self::TERM_MAX_BATCHES && \count($found) < $needed; ++$batch) {
            $criteria = CategoryCriteriaBuilder::byTerm($term, $context);
            $criteria->setLimit(self::TERM_BATCH_SIZE);
            $criteria->setOffset($batch * self::TERM_BATCH_SIZE);
            $candidates = $this->search($criteria, $context);
            foreach ($this->navigationFilter->reachable($candidates, $context) as $category) {
                if (!isset($exclude[$category->getId()])) {
                    $found[$category->getId()] = $category;
                }
            }
            if (\count($candidates) < self::TERM_BATCH_SIZE) {
                break;
            }
        }

        return \array_slice(array_values($found), 0, max(0, $needed));
    }

    /**
     * The DAL never hydrates the "parent" association (EntityHydrator skips ParentAssociationField in
     * 6.6 and 6.7), so the parents are read by id.
     *
     * @param list<CategoryEntity> $categories
     *
     * @return array<string, string> parent id => translated name
     */
    private function parentNames(array $categories, SalesChannelContext $context): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (CategoryEntity $c): ?string => $c->getParentId(), $categories))));
        if ($ids === []) {
            return [];
        }

        $names = [];
        foreach ($this->search(new Criteria($ids), $context) as $parent) {
            $names[$parent->getId()] = self::translatedName($parent);
        }

        return $names;
    }

    /**
     * @return list<CategoryEntity> reachable categories of the matching mapping entries, in mapping order
     */
    private function mappedCategories(string $term, SalesChannelContext $context): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(strtolower(...), $this->mapping($context)->idsFor($term)),
            static fn (string $id): bool => Uuid::isValid($id)
        )));
        if ($ids === []) {
            return [];
        }

        $found = [];
        foreach ($this->search(CategoryCriteriaBuilder::byIds($ids, $context), $context) as $category) {
            $found[$category->getId()] = $category;
        }

        return array_values(array_filter(array_map(static fn (string $id): ?CategoryEntity => $found[$id] ?? null, $ids)));
    }

    private function mapping(SalesChannelContext $context): CategoryMapping
    {
        $mapping = CategoryMapping::fromConfigValue($this->systemConfig->get(self::MAPPING_CONFIG_KEY, $context->getSalesChannelId()));
        if ($mapping->problem !== null) {
            $logContext = ['hint' => $mapping->problem];
            if ($mapping->problem === CategoryMapping::PROBLEM_INVALID_JSON) {
                $logContext['exception'] = \JsonException::class;
            }
            $this->logger->warning('AiChat categoryMapping partly ignored', $logContext);
        }

        return $mapping;
    }

    /**
     * @return list<CategoryEntity>
     */
    private function search(Criteria $criteria, SalesChannelContext $context): array
    {
        $entities = $this->categoryRepository->search($criteria, $context->getContext())->getEntities();

        return array_values(array_filter($entities->getElements(), static fn (mixed $c): bool => $c instanceof CategoryEntity));
    }

    /**
     * @param array<string, string> $parentNames
     *
     * @return array{categoryId: string, name: string, parentId: string, parentName: string, mapped: bool}
     */
    private static function item(CategoryEntity $category, bool $mapped, array $parentNames): array
    {
        $parentId = $category->getParentId() ?? '';

        return [
            'categoryId' => $category->getId(),
            'name' => self::translatedName($category),
            'parentId' => $parentId,
            'parentName' => $parentNames[$parentId] ?? '',
            'mapped' => $mapped,
        ];
    }

    private static function translatedName(Entity $entity): string
    {
        $name = $entity->getTranslation('name');

        return \is_string($name) ? $name : '';
    }
}
