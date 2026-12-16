<?php

namespace App\Services\Workshop;

use App\Models\Store;
use App\Models\StoreManager;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Models\WorkOrderPhoto;
use App\Models\WorkOrderPhotoEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Reglas de las fotografías de órdenes de trabajo (sin WhatsApp ni IA).
 *
 * - La foto pertenece al taller; cualquier gestor activo del taller la ve y
 *   la asocia (la autorización del gestor la hace quien llama).
 * - Asociar exige: misma tienda, orden ABIERTA, placa de la foto igual a la
 *   de la orden y foto pendiente. Todo se vuelve a validar con bloqueo de
 *   fila (orden primero, luego fotos: mismo orden que finalize()).
 * - Retirar solo mientras la orden sigue abierta: la foto vuelve a quedar
 *   pendiente (con trazabilidad), no se borra.
 * - Las fotos no cambian la revisión de la orden: son opcionales y no
 *   invalidan resúmenes ni bloquean la finalización.
 * - La placa se identifica de forma determinista (texto de la foto o botón
 *   del gestor), nunca por la IA.
 */
class WorkOrderPhotoService
{
    /** MIME permitidos (detectados en el CONTENIDO) => extensión. */
    public const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public const DIRECTORY = 'work_order_photos';

    public const SCOPE_BATCH = 'b';
    public const SCOPE_SINGLE = 's';

    /** Placa dentro de un texto: letras y números (con o sin espacio/guion entre grupos). */
    private const PLATE_IN_TEXT = '/(?<![\p{L}\p{N}])(\p{L}{2,4})[\s\-]?(\d{2,4}\p{L}?)(?![\p{L}\p{N}])/u';

    public function __construct(private readonly WorkshopQueryService $queries) {}

    public static function maxBytes(): int
    {
        return max(1, (int) config('services.workshop_photos.max_bytes', 10 * 1024 * 1024));
    }

    public static function pendingDays(): int
    {
        return max(1, (int) config('services.workshop_photos.pending_days', 7));
    }

    public static function directory(Store|int $store): string
    {
        return self::DIRECTORY . '/' . ($store instanceof Store ? $store->id : $store);
    }

    /**
     * Registra una foto ya descargada y validada. Asigna la placa del texto
     * (si es inequívoca) y la agrupa con las fotos que el mismo gestor envió
     * justo antes (mismo envío). Lanza UniqueConstraintViolationException si
     * el mismo mensaje ya se registró.
     *
     * @return array{photo: WorkOrderPhoto, ambiguous_plate: bool}
     */
    public function receive(Store $store, ?StoreManager $sender, string $senderPhone, string $wamid, string $mediaId, ?string $caption, string $mimeType, int $size, string $path): array
    {
        $caption = filled($caption) ? mb_substr(trim($caption), 0, 1024) : null;
        [$plate, $ambiguous] = $this->plateFromText($store, $caption);

        $photo = DB::transaction(function () use ($store, $sender, $senderPhone, $wamid, $mediaId, $caption, $mimeType, $size, $path, $plate) {
            $previous = $this->previousInBatch($store, $senderPhone);
            $joins = $previous && ($plate === null || $plate === $previous->plate);

            $photo = WorkOrderPhoto::create([
                'store_id' => $store->id,
                'plate' => $joins ? $previous->plate : $plate,
                'sender_store_manager_id' => $sender?->id,
                'sender_phone' => $senderPhone,
                'wamid' => $wamid,
                'media_id' => $mediaId,
                'caption' => $caption,
                'mime_type' => $mimeType,
                'size_bytes' => $size,
                'path' => $path,
                'status' => WorkOrderPhoto::STATUS_PENDING,
                'pending_since' => now(),
            ]);

            $photo->forceFill(['batch_id' => $joins ? $previous->batch_id : $photo->id])->save();
            WorkOrderPhotoEvent::record($photo, WorkOrderPhotoEvent::RECEIVED, $sender?->id, details: ['plate' => $photo->plate, 'batch_id' => $photo->batch_id]);

            return $photo;
        });

        return ['photo' => $photo, 'ambiguous_plate' => $ambiguous && $photo->plate === null];
    }

    /**
     * Placa mencionada en el texto de la foto. Con varias candidatas se
     * prefiere la única que ya tiene órdenes en este taller; si sigue
     * habiendo más de una, no se elige ninguna (ambigua).
     *
     * @return array{0: ?string, 1: bool} [placa, ambigua]
     */
    public function plateFromText(Store $store, ?string $text): array
    {
        if (blank($text) || !preg_match_all(self::PLATE_IN_TEXT, $text, $matches, PREG_SET_ORDER)) {
            return [null, false];
        }

        $plates = collect($matches)
            ->map(fn (array $m) => Vehicle::normalizePlate($m[1] . $m[2]))
            ->filter(fn (string $plate) => Vehicle::isValidPlate($plate))
            ->unique()
            ->values();

        if ($plates->count() <= 1) {
            return [$plates->first(), false];
        }

        $known = $plates->filter(fn (string $plate) => WorkOrder::withoutGlobalScope('store')
            ->where('store_id', $store->id)
            ->whereHas('vehicle', fn ($q) => $q->where('plate', $plate))
            ->exists())->values();

        return $known->count() === 1 ? [$known->first(), false] : [null, true];
    }

    /** Última foto pendiente del mismo gestor y taller dentro de la ventana de un envío. */
    private function previousInBatch(Store $store, string $senderPhone): ?WorkOrderPhoto
    {
        $minutes = max(1, (int) config('services.workshop_photos.batch_minutes', 3));

        $last = WorkOrderPhoto::withoutGlobalScope('store')
            ->where('store_id', $store->id)
            ->where('sender_phone', $senderPhone)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->orderByDesc('id')
            ->first();

        return $last?->isPending() ? $last : null;
    }

    /** Fotos pendientes que cubre un botón: el envío hasta la foto ancla (b) o solo ella (s). */
    public function scopePhotos(WorkOrderPhoto $anchor, string $scope, bool $lock = false): Collection
    {
        $query = WorkOrderPhoto::withoutGlobalScope('store')
            ->where('store_id', $anchor->store_id)
            ->where('status', WorkOrderPhoto::STATUS_PENDING)
            ->orderBy('id');

        $scope === self::SCOPE_BATCH && $anchor->batch_id
            ? $query->where('batch_id', $anchor->batch_id)->where('id', '<=', $anchor->id)
            : $query->whereKey($anchor->id);

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /**
     * Asocia (con botón) las fotos del alcance a una orden abierta del mismo
     * taller y vehículo.
     *
     * @return array{order: WorkOrder, photos: Collection<int, WorkOrderPhoto>}
     *
     * @throws WorkOrderException
     */
    public function attach(int $photoId, int $orderId, string $scope, StoreManager $manager): array
    {
        return DB::transaction(function () use ($photoId, $orderId, $scope, $manager) {
            $order = WorkOrder::withoutGlobalScope('store')->with('vehicle')->lockForUpdate()->find($orderId);
            $anchor = WorkOrderPhoto::withoutGlobalScope('store')->lockForUpdate()->find($photoId);

            if (!$anchor || $anchor->store_id !== $manager->store_id) {
                throw new WorkOrderException('photo_not_found', 'Esa foto ya no está disponible.');
            }

            if (!$order || $order->store_id !== $manager->store_id) {
                throw new WorkOrderException('order_not_found', 'Esa orden no está disponible para este taller.');
            }

            $this->assertPending($anchor);

            if (!$order->isOpen()) {
                throw new WorkOrderException('order_not_open', "La orden #{$order->id} ya está finalizada y no admite fotos.");
            }

            if ($anchor->plate === null) {
                throw new WorkOrderException('plate_required', "Primero hay que indicar de qué vehículo es la foto #{$anchor->id}.");
            }

            if ($anchor->plate !== $order->vehicle->plate) {
                throw new WorkOrderException('plate_mismatch', "La orden #{$order->id} es de {$order->vehicle->plate} y la foto #{$anchor->id} es de {$anchor->plate}: no se asoció.");
            }

            $photos = $this->scopePhotos($anchor, $scope, lock: true)
                ->filter(fn (WorkOrderPhoto $photo) => $photo->plate === $order->vehicle->plate)
                ->values();

            foreach ($photos as $photo) {
                $photo->forceFill([
                    'status' => WorkOrderPhoto::STATUS_ATTACHED,
                    'work_order_id' => $order->id,
                    'attached_by_store_manager_id' => $manager->id,
                    'attached_at' => now(),
                    'pending_since' => null,
                ])->save();

                WorkOrderPhotoEvent::record($photo, WorkOrderPhotoEvent::ATTACHED, $manager->id, $order->id);
            }

            return ['order' => $order, 'photos' => $photos];
        });
    }

    /**
     * Indica (con botón) el vehículo de las fotos del alcance: solo uno con
     * órdenes abiertas en el taller.
     *
     * @return Collection<int, WorkOrderPhoto>
     *
     * @throws WorkOrderException
     */
    public function setPlate(int $photoId, int $vehicleId, string $scope, StoreManager $manager): Collection
    {
        $vehicle = Vehicle::find($vehicleId);

        if (!$vehicle || $this->queries->openOrders($manager->store, $vehicle->plate)->isEmpty()) {
            throw new WorkOrderException('vehicle_without_open_orders', 'Ese vehículo ya no tiene órdenes abiertas en el taller.');
        }

        return DB::transaction(function () use ($photoId, $vehicle, $scope, $manager) {
            $anchor = WorkOrderPhoto::withoutGlobalScope('store')->lockForUpdate()->find($photoId);

            if (!$anchor || $anchor->store_id !== $manager->store_id) {
                throw new WorkOrderException('photo_not_found', 'Esa foto ya no está disponible.');
            }

            $this->assertPending($anchor);
            $photos = $this->scopePhotos($anchor, $scope, lock: true);

            foreach ($photos as $photo) {
                if ($photo->plate === $vehicle->plate) {
                    continue;
                }

                $before = $photo->plate;
                $photo->forceFill(['plate' => $vehicle->plate])->save();
                WorkOrderPhotoEvent::record($photo, WorkOrderPhotoEvent::PLATE_SET, $manager->id, details: ['from' => $before, 'to' => $vehicle->plate]);
            }

            return $photos;
        });
    }

    /**
     * Retira una foto de una orden ABIERTA: vuelve a quedar pendiente (sola,
     * fuera de su envío original) y el plazo de vencimiento empieza de nuevo.
     *
     * @throws WorkOrderException
     */
    public function detach(int $photoId, int $orderId, StoreManager $manager): WorkOrderPhoto
    {
        return DB::transaction(function () use ($photoId, $orderId, $manager) {
            $order = WorkOrder::withoutGlobalScope('store')->lockForUpdate()->find($orderId);
            $photo = WorkOrderPhoto::withoutGlobalScope('store')->lockForUpdate()->find($photoId);

            if (!$order || $order->store_id !== $manager->store_id || !$photo || $photo->store_id !== $manager->store_id) {
                throw new WorkOrderException('photo_not_found', 'Esa foto ya no está disponible.');
            }

            if (!$photo->isAttached() || $photo->work_order_id !== $order->id) {
                throw new WorkOrderException('not_attached', "La foto #{$photo->id} ya no está asociada a la orden #{$order->id}. No se cambió nada.");
            }

            if (!$order->isOpen()) {
                throw new WorkOrderException('order_not_open', "La orden #{$order->id} está finalizada: sus fotos ya no se pueden retirar.");
            }

            $photo->forceFill([
                'status' => WorkOrderPhoto::STATUS_PENDING,
                'work_order_id' => null,
                'attached_by_store_manager_id' => null,
                'attached_at' => null,
                'pending_since' => now(),
                'batch_id' => $photo->id,
            ])->save();

            WorkOrderPhotoEvent::record($photo, WorkOrderPhotoEvent::DETACHED, $manager->id, $order->id);

            return $photo;
        });
    }

    public function recordResent(WorkOrderPhoto $photo, StoreManager $manager): void
    {
        WorkOrderPhotoEvent::record($photo, WorkOrderPhotoEvent::RESENT, $manager->id, $photo->work_order_id);
    }

    /** Fotos pendientes del taller, más recientes primero. */
    public function pending(Store $store): Collection
    {
        return WorkOrderPhoto::withoutGlobalScope('store')
            ->where('store_id', $store->id)
            ->where('status', WorkOrderPhoto::STATUS_PENDING)
            ->with('sender')
            ->orderByDesc('id')
            ->get();
    }

    /** Fotos asociadas a una orden, en el orden en que se recibieron. */
    public function attachedTo(WorkOrder $order): Collection
    {
        return WorkOrderPhoto::withoutGlobalScope('store')
            ->where('store_id', $order->store_id)
            ->where('work_order_id', $order->id)
            ->where('status', WorkOrderPhoto::STATUS_ATTACHED)
            ->with(['sender', 'attachedBy'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Vehículos con órdenes abiertas en el taller (para elegir de cuál es una
     * foto sin placa), con la orden abierta más reciente primero.
     *
     * @return Collection<int, array{vehicle: Vehicle, open: int}>
     */
    public function openOrderVehicles(Store $store): Collection
    {
        return WorkOrder::withoutGlobalScope('store')
            ->where('store_id', $store->id)
            ->open()
            ->with('vehicle')
            ->orderByDesc('id')
            ->get()
            ->groupBy('vehicle_id')
            ->map(fn (Collection $orders) => ['vehicle' => $orders->first()->vehicle, 'open' => $orders->count()])
            ->values();
    }

    public function expiresAt(WorkOrderPhoto $photo): ?CarbonInterface
    {
        return $photo->isPending() && $photo->pending_since ? $photo->pending_since->copy()->addDays(self::pendingDays()) : null;
    }

    /**
     * Vence las fotos pendientes más antiguas que el plazo: estado expired y
     * archivo borrado (la fila y su trazabilidad se conservan). Devuelve
     * cuántas vencieron.
     */
    public function pruneExpired(): int
    {
        $limit = now()->subDays(self::pendingDays());
        $expired = 0;

        WorkOrderPhoto::withoutGlobalScope('store')
            ->where('status', WorkOrderPhoto::STATUS_PENDING)
            ->where('pending_since', '<', $limit)
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id) use ($limit, &$expired) {
                $path = DB::transaction(function () use ($id, $limit) {
                    $photo = WorkOrderPhoto::withoutGlobalScope('store')->lockForUpdate()->find($id);

                    // Pudo asociarse o retirarse mientras tanto.
                    if (!$photo || !$photo->isPending() || !$photo->pending_since || $photo->pending_since->gte($limit)) {
                        return false;
                    }

                    $path = $photo->path;
                    $photo->forceFill(['status' => WorkOrderPhoto::STATUS_EXPIRED, 'expired_at' => now(), 'path' => null, 'pending_since' => null])->save();
                    WorkOrderPhotoEvent::record($photo, WorkOrderPhotoEvent::EXPIRED);

                    return $path ?? '';
                });

                if ($path === false) {
                    return;
                }

                $expired++;

                // Después del commit: si el borrado falla, la foto ya no se ofrece
                // y el archivo huérfano solo se registra.
                if ($path !== '' && Storage::disk('local')->exists($path) && !Storage::disk('local')->delete($path)) {
                    Log::warning('WORKSHOP_PHOTO_FILE_DELETE_FAILED', ['photo_id' => $id]);
                }
            });

        if ($expired > 0) {
            Log::info('WORKSHOP_PHOTOS_EXPIRED', ['count' => $expired]);
        }

        return $expired;
    }

    /** @throws WorkOrderException */
    private function assertPending(WorkOrderPhoto $photo): void
    {
        if ($photo->isAttached()) {
            $by = $photo->attachedBy?->name;

            throw new WorkOrderException('already_attached', "La foto #{$photo->id} ya está asociada a la orden #{$photo->work_order_id}" . ($by ? " (la asoció {$by})" : '') . '. No se cambió nada.');
        }

        if ($photo->status === WorkOrderPhoto::STATUS_EXPIRED) {
            throw new WorkOrderException('photo_expired', "La foto #{$photo->id} venció sin asociarse y se eliminó. Envíala de nuevo si la necesitas.");
        }
    }
}
