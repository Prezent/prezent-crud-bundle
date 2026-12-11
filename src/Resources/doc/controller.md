Extending the base controller
=============================

You are free to extend the base CrudController in any way that you require. There
are several helper methods to help you create your own actions, and a few methods
that you can override to add extra behaviour to the built-in actions.


Helper methods
--------------

### `getConfiguration([Request $request])`

Get the CRUD configuration model. The first time you call this method you must pass a request. This is not required for any subsequent calls.


### `findObject(Request $request, mixed $id)`

Find an object by its ID. The ID value is passed on to the Doctrine repository `find` method.
If an object is not found, a `NotFoundHttpException` will be thrown.


### `getTemplate(Request $request, $action)`

Find the template to use for rendering an action. The template type (e.g. html or json) is determined
from the current request. This method takes your controller inheritance into account. For example, say
that you have the following controllers defined:

```php
namespace AppBundle\Controller;

use Prezent\CrudBundle\Controller\CrudController;

abstract class AdminController extends CrudController
{
    // ...
}

class ProductController extends AdminController
{
    // ...
}
```

Now, if you want to render a custom `view` action, you can use `getTemplate` like this:

```php
public function viewAction(Request $request)
{
    return $this->render($this->getTemplate($request, 'view'), [
        // data
    ]);
}
```

It would try and find the following template, rendering the first one that exists:

1. `@App/Product/view.html.twig`
2. `@App/Admin/view.html.twig`
3. `@PrezentCrud/Crud/view.html.twig`


### `getObjectManager([$class])`

get the Doctrine object manager responsible for a class. Defaults to the configured class.


### `getRepository([$class])`

Get the Doctrine object repository for a class. Defaults to the configured class.


Creating new objects
--------------------

Object creation is usually handled by the `empty_data` action on your form. But if
you need more complex logic or want to supply default values, then you can override
the `newInstance` method. The request is passed as the only argument, and the return
value is used as the bound object on your creation form.

Example usage:

```php
protected function newInstance(Request $request)
{
    $type = $request->query->get('type');
    $class = $this->getConfiguration($request)->getEntityClass();

    return new $class($type);
}
```


Filtering the grid
------------------

To filter the items shown in the grid, override the `configureListCriteria` method. It is passed the
request and QueryBuilder as arguments. Here you can add extra clauses. Example:

```php
protected function configureListCriteria(Request $request, QueryBuilder $qb)
{
    $qb->andWhere($qb->getRootAlias() . '.deleted IS NULL');
}
```

Never pass request parameters into the query unchecked: anything put into `orderBy()`, `where()` and similar
methods as a string is parsed as DQL. Use query parameters (`setParameter()`) for values, and only allow
known field names and `ASC`/`DESC` for sorting.


Sorting the grid
----------------

The index page sorts on the `sort_by` and `sort_order` parameters that the sort links of the grid use. They are
read from the route attributes or, when the route has none, from the query string. `sort_by` is only accepted when it is the sort field of a sortable column in the grid (its `sort_field`
option, or the column name) or the configured default sort field. `sort_order` is only accepted when it is
`ASC` or `DESC` (case-insensitive). Any other value falls back to the configured default sort.

To allow additional sort fields, override `getSortFields`. Every value it returns can be requested by users
and is put into the `ORDER BY` clause as-is, so only return fixed field names:

```php
protected function getSortFields(Grid $grid): array
{
    return array_merge(parent::getSortFields($grid), ['o.createdAt']);
}
```

You also need this override when a column type sets `sort_field` as a default in its own `configureOptions()`:
only a `sort_field` passed to `addColumn()` is picked up automatically.

If you override `indexAction` and read the sort parameters yourself, apply the same validation.
