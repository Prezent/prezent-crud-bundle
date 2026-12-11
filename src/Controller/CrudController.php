<?php

declare(strict_types=1);

namespace Prezent\CrudBundle\Controller;

use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Prezent\CrudBundle\CrudEvents;
use Prezent\CrudBundle\Event\PostFlushEvent;
use Prezent\CrudBundle\Event\PreFlushEvent;
use Prezent\CrudBundle\Event\PreSubmitEvent;
use Prezent\CrudBundle\Event\ValidationFailedEvent;
use Prezent\CrudBundle\Model\Configuration;
use Prezent\CrudBundle\Templating\TemplateGuesser;
use Prezent\Grid\Grid;
use Prezent\Grid\GridFactory;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Base crud controller
 *
 * @author Sander Marechal
 */
abstract class CrudController extends AbstractController
{
    private ?Configuration $configuration = null;

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly TemplateGuesser $templateGuesser,
        private readonly Environment $twig
    ) {
    }

    /**
     * List objects
     */
    #[Route("/")]
    public function indexAction(Request $request, GridFactory $gridFactory): Response
    {
        $configuration = $this->getConfiguration($request);

        if (!$configuration->getGridType()) {
            throw new \RuntimeException('You must set the gridType on the CRUD configuration');
        }

        $grid = $gridFactory->createGrid(
            $configuration->getGridType(),
            $configuration->getGridOptions()
        );

        [$sortField, $sortOrder] = $this->resolveSort($request, $configuration, $grid);

        // Ensure that the correct field is active, and that nothing downstream sees the raw input
        foreach (['sort_by' => $sortField, 'sort_order' => $sortOrder] as $parameter => $value) {
            $request->query->set($parameter, $value);

            if ($request->attributes->has($parameter)) {
                $request->attributes->set($parameter, $value);
            }
        }

        /** @var QueryBuilder $queryBuilder */
        $queryBuilder = $this->getRepository()->createQueryBuilder('o');

        // If no specific entity alias is given, link the sort field to the main entity
        if (!strpos($sortField, '.') && !(strpos($sortField, '_') === 0)) {
            $sortField = sprintf('o.%s', $sortField);
        }
        $queryBuilder->addOrderBy($sortField, $sortOrder);

        $this->configureListCriteria($request, $queryBuilder);

        $pager = new Pagerfanta(new QueryAdapter($queryBuilder));
        $pager->setMaxPerPage((int) $request->get('resultsPerPage', $configuration->getResultsPerPage()));
        $pager->setCurrentPage((int) $request->get('page', 1));

        return $this->render($this->getTemplate($request, 'index'), array_merge([
            'base_template' => $this->getTemplate($request, 'base'),
            'config' => $configuration,
            'grid'   => $grid->createView(),
            'pager'  => $pager,
        ], $configuration->getTemplateVariables()));
    }

    /**
     * Add a new object
     */
    #[Route("/add")]
    public function addAction(Request $request, LoggerInterface $logger): Response
    {
        $configuration = $this->getConfiguration($request);
        $dispatcher = $configuration->getEventDispatcher();
        $om = $this->getObjectManager();

        if (!$configuration->getFormType()) {
            throw new \RuntimeException('You must set the formType on the CRUD configuration');
        }

        $object = $this->newInstance($request);
        $form = $this->createForm($configuration->getFormType(), $object, $configuration->getFormOptions());

        $event = new PreSubmitEvent($configuration, $request, $object, $form);
        $dispatcher->dispatch($event, CrudEvents::PRE_SUBMIT);

        if ($event->hasResponse()) {
            return $event->getResponse();
        }

        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if ($form->isValid()) {
                $object = $form->getData();
                $om->persist($object);

                $event = new PreFlushEvent($configuration, $request, $object, $form);
                $dispatcher->dispatch($event, CrudEvents::PRE_FLUSH);

                if ($event->hasResponse()) {
                    return $event->getResponse();
                }
            }

            if ($form->isValid()) { // Check again, the PreFlushEvent may have added errors
                $event = new PostFlushEvent($configuration, $request, $object, $form);

                try {
                    $om->flush();
                    $this->addFlash('success', sprintf('flash.%s.add.success', $configuration->getName()));
                } catch (\Exception $e) {
                    $event->setException($e);
                    $logger->error($e->getMessage(), ['exception' => $e]);
                    $this->addFlash('error', sprintf('flash.%s.add.error', $configuration->getName()));
                }

                $dispatcher->dispatch($event, CrudEvents::POST_FLUSH);

                if ($event->hasResponse()) {
                    return $event->getResponse();
                }

                return $this->redirectToRoute(
                    $configuration->getRoutePrefix() . 'index',
                    $configuration->getRouteParameters()
                );
            } else {
                $event = new ValidationFailedEvent($configuration, $request, $object, $form);
                $dispatcher->dispatch($event, CrudEvents::VALIDATION_FAILED);

                if ($event->hasResponse()) {
                    return $event->getResponse();
                }
            }
        }

        return $this->render($this->getTemplate($request, 'add'), array_merge([
            'base_template' => $this->getTemplate($request, 'base'),
            'config' => $configuration,
            'form'   => $form->createView(),
            'object' => $object,
        ], $configuration->getTemplateVariables()));
    }

    /**
     * Edit an object
     */
    #[Route("/edit/{id}")]
    public function editAction(Request $request, LoggerInterface $logger, string $id): Response
    {
        $configuration = $this->getConfiguration($request);
        $dispatcher = $configuration->getEventDispatcher();
        $om = $this->getObjectManager();

        if (!$configuration->getFormType()) {
            throw new \RuntimeException('You must set the formType on the CRUD configuration');
        }

        $object = $this->findObject($request, $id);
        $form = $this->createForm($configuration->getFormType(), $object, $configuration->getFormOptions());

        $event = new PreSubmitEvent($configuration, $request, $object, $form);
        $dispatcher->dispatch($event, CrudEvents::PRE_SUBMIT);

        if ($event->hasResponse()) {
            return $event->getResponse();
        }

        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if ($form->isValid()) {
                $om->persist($object);

                $event = new PreFlushEvent($configuration, $request, $object, $form);
                $dispatcher->dispatch($event, CrudEvents::PRE_FLUSH);

                if ($event->hasResponse()) {
                    return $event->getResponse();
                }
            }

            if ($form->isValid()) { // Check again, the PreFlushEvent may have added errors
                $event = new PostFlushEvent($configuration, $request, $object, $form);

                try {
                    $om->flush();
                    $this->addFlash('success', sprintf('flash.%s.edit.success', $configuration->getName()));
                } catch (\Exception $e) {
                    $event->setException($e);
                    $logger->error($e->getMessage(), ['exception' => $e]);
                    $this->addFlash('error', sprintf('flash.%s.edit.error', $configuration->getName()));
                }

                $dispatcher->dispatch($event, CrudEvents::POST_FLUSH);

                if ($event->hasResponse()) {
                    return $event->getResponse();
                }

                return $this->redirectToRoute(
                    $configuration->getRoutePrefix() . 'index',
                    $configuration->getRouteParameters()
                );
            } else {
                $event = new ValidationFailedEvent($configuration, $request, $object, $form);
                $dispatcher->dispatch($event, CrudEvents::VALIDATION_FAILED);

                if ($event->hasResponse()) {
                    return $event->getResponse();
                }
            }
        }

        return $this->render($this->getTemplate($request, 'edit'), array_merge([
            'base_template' => $this->getTemplate($request, 'base'),
            'config' => $configuration,
            'form'   => $form->createView(),
            'object' => $object,
        ], $configuration->getTemplateVariables()));
    }

    /**
     * Delete an object
     */
    #[Route("/delete/{id}")]
    public function deleteAction(Request $request, LoggerInterface $logger, string $id): Response
    {
        $configuration = $this->getConfiguration($request);
        $dispatcher = $configuration->getEventDispatcher();
        $object = $this->findObject($request, $id);

        $event = new PreFlushEvent($configuration, $request, $object);
        $dispatcher->dispatch($event, CrudEvents::PRE_FLUSH);

        if ($event->hasResponse()) {
            return $event->getResponse();
        }

        $event = new PostFlushEvent($configuration, $request, $object);
        $om = $this->getObjectManager();
        $om->remove($object);

        try {
            $om->flush();
            $this->addFlash('success', sprintf('flash.%s.delete.success', $configuration->getName()));
        } catch (\Exception $e) {
            $event->setException($e);
            $logger->error($e->getMessage(), ['exception' => $e]);
            $this->addFlash('error', sprintf('flash.%s.delete.error', $configuration->getName()));
        }

        $dispatcher->dispatch($event, CrudEvents::POST_FLUSH);

        if ($event->hasResponse()) {
            return $event->getResponse();
        }

        return $this->redirectToRoute(
            $configuration->getRoutePrefix() . 'index',
            $configuration->getRouteParameters()
        );
    }

    /**
     * Set the configuration
     */
    protected function configure(Request $request, Configuration $configuration): void
    {
    }

    /**
     * Get the configuration
     */
    protected function getConfiguration(?Request $request = null): Configuration
    {
        if (!$this->configuration) {
            if (!$request) {
                throw new \RuntimeException('The first time getConfiguration() is called, you must pass a Request.');
            }

            $this->configuration = new Configuration($request);
            $this->configure($request, $this->configuration);
            $this->configuration->validate();
        }

        return $this->configuration;
    }

    /**
     * Generate new entity instance
     */
    protected function newInstance(Request $request): ?object
    {
        return null;
    }

    /**
     * Find an object by ID
     *
     * @throws NotFoundHttpException
     */
    protected function findObject(Request $request, string|int $id): object
    {
        $configuration = $this->getConfiguration($request);

        if (!($object = $this->getRepository()->find($id))) {
            throw $this->createNotFoundException(
                sprintf('Object %s(%s) not found', $configuration->getEntityClass(), $id)
            );
        }

        return $object;
    }

    /**
     * Determine the sort field and order for the list query
     *
     * The sort_by and sort_order query parameters are user input that ends up in the
     * ORDER BY clause, so they are only accepted when they match the grid: sort_by must
     * be the sort field of a sortable grid column (or the configured default sort field)
     * and sort_order must be ASC or DESC. Anything else falls back to the default.
     *
     * @return array{0: string, 1: 'ASC'|'DESC'}
     */
    protected function resolveSort(Request $request, Configuration $configuration, Grid $grid): array
    {
        $defaultField = $configuration->getDefaultSortField();
        $defaultOrder = $this->normalizeSortOrder($configuration->getDefaultSortOrder()) ?? 'ASC';

        $sortField = $this->takeSortParameter($request, 'sort_by');
        $sortOrder = $this->takeSortParameter($request, 'sort_order');

        if (!is_string($sortField)
            || ($sortField !== $defaultField && !in_array($sortField, $this->getSortFields($grid), true))
        ) {
            $sortField = $defaultField;
        }

        $sortOrder = is_string($sortOrder) ? $this->normalizeSortOrder($sortOrder) : null;

        return [$sortField, $sortOrder ?? $defaultOrder];
    }

    /**
     * Get the sort fields of the sortable columns in a grid
     *
     * These are the values that the grid's sort links use for the sort_by parameter.
     * Override this to allow additional sort fields. Every value returned here can be
     * requested by users and is put into the ORDER BY clause as-is.
     *
     * @return string[]
     */
    protected function getSortFields(Grid $grid): array
    {
        $view = $grid->createView();
        $fields = [];

        foreach ($grid->getColumns() as $name => $column) {
            // The sortable type extension only adds sort route parameters to sortable columns.
            // Checking the view respects column types that make themselves sortable by default.
            $columnView = isset($view->columns[$name]) ? $view->columns[$name] : null;

            if (!isset($columnView->vars['sort_route_parameters'])) {
                continue;
            }

            $options = $column->getOptions();
            $fields[] = ($options['sort_field'] ?? null) ?: (string) $name;
        }

        return $fields;
    }

    /**
     * Read a raw sort parameter and remove it from the request
     *
     * Route attributes take precedence over the query string, as with Request::get(). The value is
     * cleared so that building the grid view in getSortFields() never sees unvalidated input; the
     * index action puts the validated value back.
     */
    private function takeSortParameter(Request $request, string $parameter): mixed
    {
        if ($request->attributes->has($parameter)) {
            $value = $request->attributes->get($parameter);
            $request->attributes->set($parameter, null); // Keep the key, so the validated value is put back here
            $request->query->remove($parameter);

            return $value;
        }

        $value = $request->query->all()[$parameter] ?? null;
        $request->query->remove($parameter);

        return $value;
    }

    /**
     * Normalize a sort order to ASC or DESC, or null when it is neither
     */
    private function normalizeSortOrder(string $sortOrder): ?string
    {
        $sortOrder = strtoupper($sortOrder);

        return in_array($sortOrder, ['ASC', 'DESC'], true) ? $sortOrder : null;
    }

    /**
     * Configure list criteria
     */
    protected function configureListCriteria(Request $request, QueryBuilder $queryBuilder): void
    {
    }

    /**
     * Get the template for an action
     */
    protected function getTemplate(Request $request, string $action): string
    {
        $templates = $this->templateGuesser->guessTemplateNames([$this, $action], $request);

        foreach ($templates as $template) {
            if ($this->twig->getLoader()->exists($template)) {
                return $template;
            }
        }

        return array_shift($templates); // This ensures a proper error message about a missing template
    }

    /**
     * Get the object manager for the configured class
     *
     * @param string $class
     * @return ObjectManager
     */
    protected function getObjectManager($class = null)
    {
        return $this->doctrine->getManagerForClass($class ?: $this->getConfiguration()->getEntityClass());
    }

    /**
     * Get the repository for the configured class
     *
     * @param string $class
     * @return ObjectRepository
     */
    protected function getRepository($class = null)
    {
        return $this->getObjectManager($class)->getRepository($class ?: $this->getConfiguration()->getEntityClass());
    }
}
