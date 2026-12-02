<?php

namespace App\Core;

use RuntimeException;

/** Falha do Container ao resolver uma dependencia (mensagem diz qual e por que). */
final class ContainerException extends RuntimeException
{
}
