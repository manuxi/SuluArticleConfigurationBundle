<?php

declare(strict_types=1);

namespace Manuxi\SuluArticleConfigurationBundle\Tests\Unit\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use FOS\RestBundle\View\View;
use FOS\RestBundle\View\ViewHandlerInterface;
use Manuxi\SuluArticleConfigurationBundle\Controller\Admin\ArticleConfigurationController;
use Manuxi\SuluArticleConfigurationBundle\Entity\ArticleConfiguration;
use Manuxi\SuluArticleConfigurationBundle\Repository\ArticleConfigurationRepository;
use Manuxi\SuluArticleConfigurationBundle\Service\ArticleGroupProvider;
use Manuxi\SuluArticleConfigurationBundle\Tests\Support\TestSchemaFactory;
use PHPUnit\Framework\TestCase;
use Sulu\Article\Domain\Model\ArticleDimensionContentInterface;
use Sulu\Article\Domain\Model\ArticleInterface;
use Sulu\Article\Domain\Repository\ArticleRepositoryInterface;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormGroup;
use Sulu\Content\Application\ContentAggregator\ContentAggregatorInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Component\Security\Authorization\SecurityCondition;
use Sulu\Component\Security\SecuredControllerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class ArticleConfigurationControllerTest extends TestCase
{
    private ArticleConfigurationRepository $repository;
    private EntityManagerInterface $entityManager;
    private ArticleRepositoryInterface $articleRepository;
    private ContentAggregatorInterface $contentAggregator;
    private ViewHandlerInterface $viewHandler;
    private SecurityCheckerInterface $securityChecker;
    private ArticleGroupProvider $groupProvider;
    private ArticleConfigurationController $controller;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ArticleConfigurationRepository::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->articleRepository = $this->createMock(ArticleRepositoryInterface::class);
        $this->contentAggregator = $this->createMock(ContentAggregatorInterface::class);
        $this->viewHandler = $this->createMock(ViewHandlerInterface::class);
        $this->securityChecker = $this->createMock(SecurityCheckerInterface::class);
        $this->groupProvider = $this->createMock(ArticleGroupProvider::class);

        $this->controller = new ArticleConfigurationController(
            $this->repository,
            $this->entityManager,
            $this->articleRepository,
            $this->contentAggregator,
            TestSchemaFactory::createSchema(),
            $this->viewHandler,
            $this->securityChecker,
            $this->groupProvider,
        );
    }

    /**
     * Two article groups: "blog" with article_blog, "news" with article_news.
     */
    private function mockTwoGroups(): void
    {
        $this->groupProvider->method('getGroups')->willReturn([
            'blog' => new FormGroup('blog', 'Blog', ['article_blog']),
            'news' => new FormGroup('news', 'News', ['article_news']),
        ]);
        $this->groupProvider->method('getGroupIdentifier')->willReturnMap([
            ['article_blog', 'blog'],
            ['article_news', 'news'],
        ]);
    }

    public function testIsSecuredByTheArticleContext(): void
    {
        $this->assertInstanceOf(SecuredControllerInterface::class, $this->controller);
        $this->assertSame('sulu.article.articles', $this->controller->getSecurityContext());
        $this->assertSame('de', $this->controller->getLocale(new Request(['locale' => 'de'])));
        $this->assertNull($this->controller->getLocale(new Request()));
    }

    public function testGetActionChecksTheViewPermissionOfTheArticleGroup(): void
    {
        $this->mockTwoGroups();
        $this->mockArticleWithTemplateKey('article_news');
        $this->viewHandler->method('handle')->willReturn(new Response());

        $this->securityChecker->expects($this->once())
            ->method('checkPermission')
            ->with(
                $this->callback(fn (SecurityCondition $condition) => 'sulu.article.articles_news' === $condition->getSecurityContext()
                    && 'de' === $condition->getLocale()),
                PermissionTypes::VIEW,
            );

        $this->controller->getAction('123-456', new Request(['locale' => 'de']));
    }

    public function testPutActionChecksTheEditPermissionOfTheArticleGroupBeforeWriting(): void
    {
        $this->mockTwoGroups();
        $this->mockArticleWithTemplateKey('article_blog');

        $this->securityChecker->expects($this->once())
            ->method('checkPermission')
            ->with(
                $this->callback(fn (SecurityCondition $condition) => 'sulu.article.articles_blog' === $condition->getSecurityContext()),
                PermissionTypes::EDIT,
            )
            ->willThrowException(new AccessDeniedException());

        $this->repository->expects($this->never())->method('findByArticleId');
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->never())->method('flush');

        $this->expectException(AccessDeniedException::class);

        $this->controller->putAction('123-456', new Request(['locale' => 'de'], [], [], [], [], [], json_encode(['default' => true])));
    }

    public function testWithOneArticleGroupOnlyTheGeneralContextApplies(): void
    {
        $this->groupProvider->method('getGroups')->willReturn([
            'default' => new FormGroup('default', 'Default', ['article_blog']),
        ]);
        $this->mockArticleWithTemplateKey('article_blog');
        $this->viewHandler->method('handle')->willReturn(new Response());

        // the general context is checked by Sulu's security listener (SecuredControllerInterface), not here
        $this->securityChecker->expects($this->never())->method('checkPermission');

        $this->controller->getAction('123-456', new Request(['locale' => 'de']));
    }

    private function mockArticleWithTemplateKey(?string $templateKey): void
    {
        if ($templateKey) {
            $article = $this->createMock(ArticleInterface::class);
            $this->articleRepository->method('findOneBy')->willReturn($article);

            $dimensionContent = $this->createMock(ArticleDimensionContentInterface::class);
            $dimensionContent->method('getTemplateKey')->willReturn($templateKey);
            $this->contentAggregator->method('aggregate')->willReturn($dimensionContent);
        } else {
            $this->articleRepository->method('findOneBy')->willReturn(null);
        }
    }

    public function testGetActionFound(): void
    {
        $articleId = '123-456';
        $templateKey = 'article_blog';

        $this->mockArticleWithTemplateKey($templateKey);

        $configuration = new ArticleConfiguration();
        $configuration->setArticleId($articleId);
        $configuration->setTemplateKey($templateKey);
        $configuration->setDefault(true);
        $configuration->setData(['layoutStyle' => 'wide']);

        $this->repository->expects($this->once())
            ->method('findByArticleId')
            ->with($articleId)
            ->willReturn($configuration);

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(function (View $view) use ($articleId, $templateKey) {
                $data = $view->getData();
                return \is_array($data)
                    && $data['id'] === $articleId
                    && $data['templateKey'] === $templateKey
                    && $data['default'] === true
                    && $data['layoutStyle'] === 'wide';
            }))
            ->willReturn(new Response());

        $request = new Request();
        $this->controller->getAction($articleId, $request);
    }

    public function testGetActionNotFound(): void
    {
        $articleId = '123-456';

        $this->mockArticleWithTemplateKey(null);

        $this->repository->expects($this->once())
            ->method('findByArticleId')
            ->with($articleId)
            ->willReturn(null);

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(function (View $view) use ($articleId) {
                $data = $view->getData();
                return \is_array($data)
                    && $data['id'] === $articleId
                    && $data['templateKey'] === null
                    && $data['default'] === false;
            }))
            ->willReturn(new Response());

        $request = new Request();
        $this->controller->getAction($articleId, $request);
    }

    public function testPutActionNew(): void
    {
        $articleId = '123-456';
        $templateKey = 'article_blog';

        $this->mockArticleWithTemplateKey($templateKey);

        $this->repository->expects($this->once())
            ->method('findByArticleId')
            ->with($articleId)
            ->willReturn(null);

        $this->entityManager->expects($this->once())
            ->method('persist');

        $this->entityManager->expects($this->once())
            ->method('flush');

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(function (View $view) use ($templateKey) {
                $data = $view->getData();
                return \is_array($data) && $data['templateKey'] === $templateKey;
            }))
            ->willReturn(new Response());

        $request = new Request([], [], [], [], [], [], json_encode([
            'layoutStyle' => 'wide',
        ]));

        $this->controller->putAction($articleId, $request);
    }

    public function testPutActionExisting(): void
    {
        $articleId = '123-456';
        $templateKey = 'article_blog';

        $this->mockArticleWithTemplateKey($templateKey);

        $configuration = new ArticleConfiguration();
        $configuration->setArticleId($articleId);

        $this->repository->expects($this->once())
            ->method('findByArticleId')
            ->with($articleId)
            ->willReturn($configuration);

        $this->entityManager->expects($this->never())
            ->method('persist');

        $this->entityManager->expects($this->once())
            ->method('flush');

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->willReturn(new Response());

        $request = new Request([], [], [], [], [], [], json_encode([
            'layoutStyle' => 'narrow',
        ]));

        $this->controller->putAction($articleId, $request);
    }

    public function testPutActionWithDefault(): void
    {
        $articleId = '123-456';
        $templateKey = 'article_blog';

        $this->mockArticleWithTemplateKey($templateKey);

        $configuration = new ArticleConfiguration();
        $configuration->setArticleId($articleId);

        $this->repository->expects($this->once())
            ->method('findByArticleId')
            ->with($articleId)
            ->willReturn($configuration);

        $this->repository->expects($this->once())
            ->method('clearDefaultsForTemplate')
            ->with($templateKey, $articleId);

        $this->entityManager->expects($this->once())
            ->method('flush');

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(function (View $view) use ($articleId, $templateKey) {
                $data = $view->getData();
                return \is_array($data)
                    && $data['id'] === $articleId
                    && $data['templateKey'] === $templateKey
                    && $data['default'] === true;
            }))
            ->willReturn(new Response());

        $request = new Request([], [], [], [], [], [], json_encode([
            'default' => true,
            'layoutStyle' => 'wide',
        ]));

        $this->controller->putAction($articleId, $request);
    }

    public function testPutActionIgnoresTemplateKeyFromRequest(): void
    {
        $articleId = '123-456';
        $realTemplateKey = 'article_blog';
        $fakeTemplateKey = 'fake_injected_key';

        $this->mockArticleWithTemplateKey($realTemplateKey);

        $configuration = new ArticleConfiguration();
        $configuration->setArticleId($articleId);

        $this->repository->expects($this->once())
            ->method('findByArticleId')
            ->willReturn($configuration);

        $this->entityManager->expects($this->once())
            ->method('flush');

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(function (View $view) use ($realTemplateKey, $fakeTemplateKey) {
                $data = $view->getData();
                return \is_array($data)
                    && $data['templateKey'] === $realTemplateKey
                    && $data['templateKey'] !== $fakeTemplateKey;
            }))
            ->willReturn(new Response());

        $request = new Request([], [], [], [], [], [], json_encode([
            'templateKey' => $fakeTemplateKey,
            'layoutStyle' => 'wide',
        ]));

        $this->controller->putAction($articleId, $request);
    }

    public function testGetActionReturnsAllFields(): void
    {
        $articleId = 'test-uuid';

        $this->mockArticleWithTemplateKey(null);

        $this->repository->expects($this->once())
            ->method('findByArticleId')
            ->willReturn(null);

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(function (View $view) {
                $data = $view->getData();
                $expectedFields = [
                    'id', 'articleId', 'templateKey', 'default',
                    'layoutStyle', 'showToc', 'showReadingTime',
                    'showAuthorBox', 'showRelated', 'enableSidebar', 'sidebarPosition',
                    'enableShareButtons', 'enablePrint',
                    'hidePublishDate',
                    'customCssClass',
                ];

                foreach ($expectedFields as $field) {
                    if (!\array_key_exists($field, $data)) {
                        return false;
                    }
                }

                return true;
            }))
            ->willReturn(new Response());

        $request = new Request();
        $this->controller->getAction($articleId, $request);
    }

    public function testPutActionStoresSanitizedDataFromSchema(): void
    {
        $articleId = '123-456';
        $this->mockArticleWithTemplateKey(TestSchemaFactory::BLOG_TEMPLATE);

        $configuration = new ArticleConfiguration();
        $configuration->setArticleId($articleId);
        $this->repository->method('findByArticleId')->willReturn($configuration);
        $this->viewHandler->method('handle')->willReturn(new Response());

        $request = new Request([], [], [], [], [], [], json_encode([
            'layoutStyle' => 'fullwidth',
            'showToc' => false,
            'showRelated' => false,
            'readingSpeed' => '300',
            'customCssClass' => ' highlight ',
            'injected' => 'value',
        ]));

        $this->controller->putAction($articleId, $request);

        $data = $configuration->getData();
        $this->assertSame('narrow', $data['layoutStyle'], 'Values outside of the template options fall back to its default.');
        $this->assertArrayNotHasKey('showToc', $data, 'Fields removed for the template must not be stored.');
        $this->assertFalse($data['showRelated']);
        $this->assertSame(300, $data['readingSpeed']);
        $this->assertSame('highlight', $data['customCssClass']);
        $this->assertArrayNotHasKey('injected', $data);
        $this->assertTrue($data['enableSidebar']);
    }

    public function testPutActionCastsDefaultFlagToBool(): void
    {
        $articleId = '123-456';
        $this->mockArticleWithTemplateKey(TestSchemaFactory::BLOG_TEMPLATE);

        $configuration = new ArticleConfiguration();
        $this->repository->method('findByArticleId')->willReturn($configuration);
        $this->repository->expects($this->once())->method('clearDefaultsForTemplate')->with(TestSchemaFactory::BLOG_TEMPLATE, $articleId);
        $this->viewHandler->method('handle')->willReturn(new Response());

        $this->controller->putAction($articleId, new Request([], [], [], [], [], [], json_encode(['default' => 1])));

        $this->assertTrue($configuration->isDefault());
    }

    public function testGetActionUsesTemplateSchemaOfTheArticle(): void
    {
        $articleId = 'test-uuid';
        $this->mockArticleWithTemplateKey(TestSchemaFactory::BLOG_TEMPLATE);

        $configuration = new ArticleConfiguration();
        $configuration->setArticleId($articleId);
        $configuration->setTemplateKey('old_template');
        $configuration->setData(['showToc' => true, 'layoutStyle' => 'wide']);
        $this->repository->method('findByArticleId')->willReturn($configuration);

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(function (View $view): bool {
                $data = $view->getData();

                return TestSchemaFactory::BLOG_TEMPLATE === $data['templateKey']
                    && 'wide' === $data['layoutStyle']
                    && !\array_key_exists('showToc', $data);
            }))
            ->willReturn(new Response());

        $this->controller->getAction($articleId, new Request());
    }

    public function testGetActionFallsBackToStoredTemplateKey(): void
    {
        $articleId = 'test-uuid';
        $this->mockArticleWithTemplateKey(null);

        $configuration = new ArticleConfiguration();
        $configuration->setArticleId($articleId);
        $configuration->setTemplateKey(TestSchemaFactory::BLOG_TEMPLATE);
        $this->repository->method('findByArticleId')->willReturn($configuration);

        $this->viewHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(static fn (View $view): bool => TestSchemaFactory::BLOG_TEMPLATE === $view->getData()['templateKey']
                && !\array_key_exists('showToc', $view->getData())))
            ->willReturn(new Response());

        $this->controller->getAction($articleId, new Request());
    }
}
