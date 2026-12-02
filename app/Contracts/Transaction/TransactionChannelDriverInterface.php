<?php

declare(strict_types=1);

namespace App\Contracts\Transaction;

use App\DTOs\Transaction\CalculatedTransactionDTO;
use App\DTOs\Transaction\CreateTransactionDTO;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;

interface TransactionChannelDriverInterface
{
    public function validate(CreateTransactionDTO $dto, Outlet $outlet, User $actor): void;

    public function calculate(CreateTransactionDTO $dto, Outlet $outlet): CalculatedTransactionDTO|array;

    public function fulfill(Transaction $transaction, CreateTransactionDTO $dto, Outlet $outlet, User $actor): Transaction;
}
