<?php

namespace App\Queue;

use RuntimeException;

/** Payload que nao vira um Job: JSON quebrado, classe inexistente ou que nao estende Job. */
final class InvalidJobPayload extends RuntimeException
{
}
