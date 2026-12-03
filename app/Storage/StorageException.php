<?php

namespace App\Storage;

use RuntimeException;

/** Falha inesperada de um disco (rede, credencial, cota). Nunca carrega credencial na mensagem. */
final class StorageException extends RuntimeException
{
}
