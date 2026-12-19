<?php

declare(strict_types=1);

namespace App\Catalog\Controller;

use Marko\Core\Container\ContainerInterface;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\View\ViewInterface;
use Twig\Environment;

final class CatalogController
{
    public function __construct(private ViewInterface $view, private ContainerInterface $container) {}

    #[Get('/')]
    public function index(): Response
    {
        // The cold Twig variant shares its environment with the controller.
        $twig = $this->container->resolvedInstances()[Environment::class] ?? null;
        $twig?->addGlobal('catalogMessage', 'Open today');

        return $this->view->render('catalog::index', [
            'title' => 'Tea & <Coffee>',
            'available' => true,
            'price' => '€5',
            'notice' => 'Sold out',
            'shop' => 'Market',
            'days' => ['Saturday', 'Sunday'],
        ]);
    }
}
