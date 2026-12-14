<?php

declare(strict_types=1);

namespace App\Admin\Services;

use RuntimeException;
use Throwable;

/**
 * 店を作れなかった（ShopCreator::create）。作りかけを片付けたか（null は片付ける物が無かった）を持つ
 */
final class ShopCreationFailed extends RuntimeException
{
    public function __construct(Throwable $cause, public readonly ?bool $cleaned)
    {
        parent::__construct('店を作れませんでした: '.$cause::class, previous: $cause);
    }
}
