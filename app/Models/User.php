<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property int|null $contribuyente_id
 * @property-read Contribuyente|null $contribuyente
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'contribuyente_id',
    ];

    /**
     * @return BelongsTo<Contribuyente, $this>
     */
    public function contribuyente(): BelongsTo
    {
        return $this->belongsTo(Contribuyente::class);
    }

    /**
     * Las notificaciones del panel usan el modelo propio (podable y con
     * su representación para la campana) en lugar de DatabaseNotification.
     *
     * @return MorphMany<Notificacion, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(Notificacion::class, 'notifiable')->latest();
    }

    /**
     * Lo que muestra la campana del panel: el contador de no leídas y las
     * cinco más recientes. Lo comparten el prop `campana` y su consulta
     * periódica.
     *
     * @return array{no_leidas: int, recientes: list<array{id: string, titulo: string, mensaje: string, url: string|null, leida: bool, creada_en: string|null}>}
     */
    public function campana(): array
    {
        return [
            'no_leidas' => $this->unreadNotifications()->count(),
            'recientes' => array_values($this->notifications()
                ->limit(5)
                ->get()
                ->map(fn (Notificacion $notificacion): array => $notificacion->paraPanel())
                ->all()),
        ];
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
