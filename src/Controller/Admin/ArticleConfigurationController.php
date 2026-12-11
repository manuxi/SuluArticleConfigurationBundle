<?php

declare(strict_types=1);

namespace Manuxi\SuluArticleConfigurationBundle\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use FOS\RestBundle\View\ViewHandlerInterface;
use Manuxi\SuluArticleConfigurationBundle\Entity\ArticleConfiguration;
use Manuxi\SuluArticleConfigurationBundle\Repository\ArticleConfigurationRepository;
use Manuxi\SuluArticleConfigurationBundle\Schema\ConfigurationSchema;
use Manuxi\SuluArticleConfigurationBundle\Service\ArticleGroupProvider;
use Sulu\Article\Domain\Repository\ArticleRepositoryInterface;
use Sulu\Article\Infrastructure\Sulu\Admin\ArticleAdmin;
use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Infrastructure\Doctrine\DimensionContentQueryEnhancer;
use Sulu\Component\Rest\AbstractRestController;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Component\Security\Authorization\SecurityCondition;
use Sulu\Component\Security\SecuredControllerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The article configuration belongs to the article: reading it needs the view permission, changing it the edit
 * permission on articles. Sulu's security listener checks the general article context by the request method (as for
 * Sulu's own article controller); with more than one article group the context of the article's group is checked as
 * well, like the configuration tab in the admin does.
 */
#[Route('/admin/api')]
class ArticleConfigurationController extends AbstractRestController implements SecuredControllerInterface
{
    public function __construct(
        private ArticleConfigurationRepository $repository,
        private EntityManagerInterface $entityManager,
        private ArticleRepositoryInterface $articleRepository,
        private ContentAggregatorInterface $contentAggregator,
        private ConfigurationSchema $schema,
        ViewHandlerInterface $viewHandler,
        private SecurityCheckerInterface $securityChecker,
        private ArticleGroupProvider $groupProvider,
    ) {
        parent::__construct($viewHandler);
    }

    #[Route(
        path: '/article-configurations/{id}',
        name: 'app.get_article_configurations',
        methods: ['GET'],
        defaults: ['_format' => 'json']
    )]
    public function getAction(string $id, Request $request): Response
    {
        $locale = $request->query->get('locale', 'en');
        $configuration = $this->repository->findByArticleId($id);
        $templateKey = $this->getTemplateKeyFromArticle($id, $locale) ?? $configuration?->getTemplateKey();
        $this->checkGroupPermission($templateKey, $locale, PermissionTypes::VIEW);

        if (!$configuration) {
            return $this->handleView($this->view($this->getDefaultData($id, $templateKey)));
        }

        return $this->handleView($this->view($this->serializeConfiguration($configuration, $templateKey)));
    }

    #[Route(
        path: '/article-configurations/{id}',
        name: 'app.put_article_configurations',
        methods: ['PUT'],
        defaults: ['_format' => 'json']
    )]
    public function putAction(string $id, Request $request): Response
    {
        $locale = $request->query->get('locale', 'en');
        $templateKey = $this->getTemplateKeyFromArticle($id, $locale);
        $this->checkGroupPermission($templateKey, $locale, PermissionTypes::EDIT);

        $configuration = $this->repository->findByArticleId($id);

        if (!$configuration) {
            $configuration = new ArticleConfiguration();
            $configuration->setArticleId($id);
            $this->entityManager->persist($configuration);
        }

        $data = $request->toArray();

        $configuration->setTemplateKey($templateKey);

        $default = (bool) ($data['default'] ?? false);
        if ($default && $templateKey) {
            $this->repository->clearDefaultsForTemplate($templateKey, $id);
        }
        $configuration->setDefault($default);

        $configuration->setData($this->schema->sanitize($templateKey, $data));

        $this->entityManager->flush();

        return $this->handleView($this->view($this->serializeConfiguration($configuration, $templateKey)));
    }

    public function getSecurityContext(): string
    {
        return ArticleAdmin::SECURITY_CONTEXT;
    }

    public function getLocale(Request $request): ?string
    {
        $locale = $request->query->get('locale');

        return \is_string($locale) && '' !== $locale ? $locale : null;
    }

    /**
     * With more than one article group every group has its own security context (as in ArticleAdmin); the general
     * context alone would let an editor of one group read and change the configuration of articles of another group.
     */
    private function checkGroupPermission(?string $templateKey, string $locale, string $permission): void
    {
        if (null === $templateKey || \count($this->groupProvider->getGroups()) < 2) {
            return;
        }

        $groupIdentifier = $this->groupProvider->getGroupIdentifier($templateKey);
        if (null === $groupIdentifier) {
            return;
        }

        $this->securityChecker->checkPermission(
            new SecurityCondition(ArticleAdmin::getArticleSecurityContext($groupIdentifier), $locale),
            $permission,
        );
    }

    private function getTemplateKeyFromArticle(string $articleId, string $locale): ?string
    {
        try {
            $article = $this->articleRepository->findOneBy(
                [
                    'uuid' => $articleId,
                    'locale' => $locale,
                    'stage' => DimensionContentInterface::STAGE_DRAFT,
                ],
                [
                    ArticleRepositoryInterface::SELECT_ARTICLE_CONTENT => [
                        DimensionContentQueryEnhancer::GROUP_SELECT_CONTENT_ADMIN => true,
                    ],
                ]
            );

            if (!$article) {
                return null;
            }

            $dimensionContent = $this->contentAggregator->aggregate($article, [
                'locale' => $locale,
                'stage' => DimensionContentInterface::STAGE_DRAFT,
            ]);

            return $dimensionContent->getTemplateKey();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getDefaultData(string $id, ?string $templateKey): array
    {
        return \array_merge(
            [
                'id' => $id,
                'articleId' => $id,
                'templateKey' => $templateKey,
                'default' => false,
            ],
            $this->schema->getDefaults($templateKey)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeConfiguration(ArticleConfiguration $configuration, ?string $templateKey): array
    {
        return \array_merge(
            [
                'id' => $configuration->getArticleId(),
                'articleId' => $configuration->getArticleId(),
                'templateKey' => $templateKey ?? $configuration->getTemplateKey(),
                'default' => $configuration->isDefault(),
            ],
            $this->schema->sanitize($templateKey ?? $configuration->getTemplateKey(), $configuration->getData())
        );
    }
}
