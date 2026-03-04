<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CheckoutRequest;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {}

    public function store(CheckoutRequest $request): JsonResponse
    {
        $order = $this->orderService->create($request->validated());

        return response()->json([
            'order_id' => $order->id,
            'total_usd' => $order->total_usd,
            'total_byn' => $order->total_byn,
        ], 201);
    }
}
