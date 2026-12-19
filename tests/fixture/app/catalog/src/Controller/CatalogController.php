<?php

declare(strict_types=1);

namespace App\Catalog\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\View\ViewInterface;

final class CatalogController
{
    public function __construct(private ViewInterface $view) {}

    #[Get('/')]
    public function index(): Response
    {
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
