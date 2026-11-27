<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Notificación del panel (canal `database`). Toda notificación guarda la
 * misma forma en `data` (tipo, titulo, mensaje, url), así la campana y el
 * listado las muestran sin conocer cada tipo.
 */
class Notificacion extends DatabaseNotification
{
    use MassPrunable;

    /** Días que se conserva una notificación ya leída. */
    public const DIAS_DE_RETENCION = 90;

    /**
     * Poda (model:prune diario): las leídas hace más de 90 días se borran;
     * las no leídas se conservan hasta que el usuario las vea.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereNotNull('read_at')
            ->where('read_at', '<', now()->subDays(self::DIAS_DE_RETENCION));
    }

    /**
     * Representación para el panel (campana y listado).
     *
     * @return array{id: string, titulo: string, mensaje: string, url: string|null, leida: bool, creada_en: string|null}
     */
    public function paraPanel(): array
    {
        return [
            'id' => $this->id,
            'titulo' => $this->dato('titulo') ?? 'Notificación',
            'mensaje' => $this->dato('mensaje') ?? '',
            'url' => $this->url(),
            'leida' => $this->read_at !== null,
            'creada_en' => $this->created_at?->format('d/m/Y H:i'),
        ];
    }

    /**
     * Destino al abrirla: solo rutas internas del panel, nunca una URL
     * externa guardada en `data` (redirección abierta).
     */
    public function url(): ?string
    {
        $url = $this->dato('url');

        return $url !== null && str_starts_with($url, '/') && ! str_starts_with($url, '//')
            ? $url
            : null;
    }

    private function dato(string $clave): ?string
    {
        $valor = $this->data[$clave] ?? null;

        return is_string($valor) ? $valor : null;
    }
}
