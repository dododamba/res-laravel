<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

/**
 * [BE-035 / SYNC-005] Pièces jointes base64 d'une fiche habitat reçue par /sync.
 *
 * - Contrôle AVANT toute écriture (prepare) : base64 illisible, type de fichier non accepté par la
 *   collection, fichier trop volumineux → erreurs par document (`documents.<i>`) : la fiche est
 *   `rejected` / `validation` au lieu d'être acceptée en perdant la photo en silence.
 * - Type réel détecté sur le contenu (finfo), pas sur l'en-tête déclaré ; SVG/HTML refusés.
 * - Un fichier identique (empreinte SHA-256) n'est jamais attaché deux fois à la même fiche.
 * - Les fichiers écrits pendant le traitement d'une fiche sont supprimés du disque si la transaction
 *   de la fiche est annulée (discard) : pas de fichier orphelin.
 */
class SyncMediaAttacher
{
    /** Collections de Maison (registerMediaCollections) et types acceptés. */
    private const COLLECTIONS = [
        'photos_habitation' => ['image/jpeg', 'image/png', 'image/webp'],
        'documents_cadastre' => ['application/pdf', 'image/jpeg', 'image/png'],
    ];

    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    /** @var array<int, Media> médias écrits pour la fiche en cours */
    private array $written = [];

    /**
     * @return array{0: array<int, array{collection: string, bytes: string, mime: string, hash: string, type: string, label: ?string}>, 1: array<string, array<int, string>>}
     */
    public function prepare(mixed $documents): array
    {
        if ($documents === null) {
            return [[], []];
        }
        if (! is_array($documents) || ! array_is_list($documents)) {
            return [[], ['documents' => ['La liste des documents est mal formée.']]];
        }

        $prepared = [];
        $errors = [];
        $maxSize = (int) config('media-library.max_file_size', 10 * 1024 * 1024);

        foreach ($documents as $i => $doc) {
            $key = "documents.$i";
            if (! is_array($doc)) {
                $errors[$key][] = 'Document mal formé.';

                continue;
            }

            $content = $this->content($doc);
            if ($content === null) {
                continue; // emplacement non rempli (aucune pièce jointe) : rien à enregistrer
            }

            $data = preg_match('#^data:[^;,]*(;[^,]*)?,#', $content, $m) ? substr($content, strlen($m[0])) : $content;
            $bytes = base64_decode(preg_replace('/\s+/', '', $data), true);
            if ($bytes === false || $bytes === '') {
                $errors[$key][] = 'Contenu du document illisible (base64 invalide) : reprenez la photo ou le fichier.';

                continue;
            }
            if (strlen($bytes) > $maxSize) {
                $errors[$key][] = 'Fichier trop volumineux (maximum '.round($maxSize / 1048576).' Mo).';

                continue;
            }

            $type = is_string($doc['type'] ?? null) ? $doc['type'] : 'facade';
            $collection = in_array($type, ['foncier', 'cadastre'], true) ? 'documents_cadastre' : 'photos_habitation';
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
            if (! in_array($mime, self::COLLECTIONS[$collection], true)) {
                $errors[$key][] = 'Type de fichier non accepté ('.$mime.') : formats autorisés '
                    .implode(', ', self::COLLECTIONS[$collection]).'.';

                continue;
            }

            $prepared[] = [
                'collection' => $collection,
                'bytes' => $bytes,
                'mime' => $mime,
                'hash' => hash('sha256', $bytes),
                'type' => $type,
                'label' => is_string($doc['label'] ?? null) ? $doc['label'] : null,
            ];
        }

        return [$prepared, $errors];
    }

    /**
     * Attache les documents préparés (dans la transaction de la fiche). Une erreur de stockage lève
     * une exception : la fiche est annulée (`server_error`) et discard() efface les fichiers déjà écrits.
     */
    public function attach(HasMedia $model, array $prepared): void
    {
        if ($prepared === []) {
            return;
        }

        $known = $model->media()->get()
            ->map(fn (Media $m) => $m->getCustomProperty('sync_hash'))
            ->filter()
            ->all();

        foreach ($prepared as $doc) {
            if (in_array($doc['hash'], $known, true)) {
                continue;
            }

            $tmp = sys_get_temp_dir().'/sync_'.Str::uuid().'.'.self::EXTENSIONS[$doc['mime']];
            try {
                file_put_contents($tmp, $doc['bytes']);
                $media = $model->addMedia($tmp)
                    ->usingFileName(Str::uuid().'.'.self::EXTENSIONS[$doc['mime']])
                    ->withCustomProperties(['sync_hash' => $doc['hash'], 'type' => $doc['type'], 'label' => $doc['label']])
                    ->toMediaCollection($doc['collection']);
                $this->written[] = $media;
                $known[] = $doc['hash'];
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /** La fiche est validée : les fichiers écrits restent. */
    public function commit(): void
    {
        $this->written = [];
    }

    /** La fiche est annulée : supprime du disque les fichiers écrits pendant son traitement. */
    public function discard(): void
    {
        foreach ($this->written as $media) {
            try {
                $dir = PathGeneratorFactory::create($media)->getPath($media);
                Storage::disk($media->disk)->deleteDirectory(rtrim($dir, '/'));
                if ($media->conversions_disk && $media->conversions_disk !== $media->disk) {
                    Storage::disk($media->conversions_disk)->deleteDirectory(rtrim($dir, '/'));
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->written = [];
    }

    private function content(array $doc): ?string
    {
        $base64 = $doc['base64'] ?? null;
        if (is_string($base64) && trim($base64) !== '') {
            return trim($base64);
        }
        // Ancien format : aperçu porté par `preview` uniquement lorsqu'il s'agit d'une data URI.
        $preview = $doc['preview'] ?? null;
        if (is_string($preview) && str_starts_with($preview, 'data:')) {
            return $preview;
        }

        return null;
    }
}
