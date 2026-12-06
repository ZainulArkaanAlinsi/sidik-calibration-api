<?php

namespace App\Services\Simulasi;

use RuntimeException;

/** `bersihkan` ditolak sementara: masih ada job sertifikat simulasi yang berjalan. */
class SimulasiSibuk extends RuntimeException {}
