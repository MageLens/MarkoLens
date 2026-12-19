<?php

declare(strict_types=1);

namespace App\Catalog\Controller;

use Latte\Engine;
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
        // Only a shared environment should expose the controller's global to the main view.
        if ($this->container->has(Environment::class)) {
            $twig = $this->container->get(Environment::class);
            $twig->addGlobal('catalogMessage', 'Open today');
            $partial = $twig->render('catalog::partial');
        } else {
            $latte = $this->container->get(Engine::class);
            if ($latte === $this->container->get(Engine::class)) {
                throw new \LogicException('Expected separate Latte engines');
            }
            $partial = $latte->renderToString('catalog::partial', ['label' => 'Open today']);
        }

        return $this->view->render('catalog::index', [
            'title' => 'Tea & <Coffee>',
            'available' => true,
            'price' => '€5',
            'notice' => 'Sold out',
            'shop' => 'Market',
            'days' => ['Saturday', 'Sunday'],
            'partial' => trim($partial),
        ]);
    }
}
