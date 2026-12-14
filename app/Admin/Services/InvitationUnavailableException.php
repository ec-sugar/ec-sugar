<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Core\UserFacingException;
use DomainException;

/**
 * 使えない招待（無い・期限切れ・使用済み・取り消し・止めたアカウントあて）。どれかは見せない（同じ文で答える）
 */
final class InvitationUnavailableException extends DomainException implements UserFacingException
{
    public function __construct()
    {
        parent::__construct('この招待のリンクは使えません（期限が切れたか、取り消されたか、もう使われています）。招待した人に、もう一度送ってもらってください。');
    }

    public function status(): int
    {
        return 404;
    }
}
