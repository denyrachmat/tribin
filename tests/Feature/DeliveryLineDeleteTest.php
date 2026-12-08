<?php

namespace Tests\Feature;

use App\Http\Controllers\DeliveryController;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DeliveryLineDeleteTest extends TestCase
{
    public function test_delete_line_route_is_registered(): void
    {
        $match = null;
        foreach (Route::getRoutes() as $route) {
            if ($route->uri() === 'confirmation/form/delivery/line/{id}'
                && in_array('DELETE', $route->methods(), true)) {
                $match = $route;
                break;
            }
        }

        $this->assertNotNull(
            $match,
            'DELETE confirmation/form/delivery/line/{id} route is not registered.'
        );
        $this->assertSame(
            DeliveryController::class . '@deleteLineConfirmation',
            $match->getActionName()
        );
    }

    public function test_controller_exposes_delete_line_confirmation(): void
    {
        $this->assertTrue(
            method_exists(DeliveryController::class, 'deleteLineConfirmation')
        );
    }

    // The JSON 404 assertion for an unresolvable id cannot run without a database:
    // the controller resolves the line through the dedicated connection before any
    // authorization logic, so it is intentionally omitted here.
}
