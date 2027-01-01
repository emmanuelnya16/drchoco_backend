<?php

namespace App\Gestion\Portal;

use App\Api\ApiException;
use App\Media\ImageLimits;
use App\Media\ImageMetadataStripper;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Photo de la preuve d'un versement (espace fournisseurs et partenaires, 01/01/2027) : reçu Orange Money ou MTN,
 * bordereau de virement. Mêmes règles que les captures de paiement des clients : JPEG, PNG ou WebP, 10 Mo au plus,
 * métadonnées retirées (lieu de la photo, appareil).
 */
final class ProofImage
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    private const MIME_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * Fichier `file` du formulaire, ou null s'il est absent et facultatif.
     *
     * @return array{bytes: string, mime: string, extension: string}|null
     */
    public static function read(Request $request, bool $required): ?array
    {
        $tooLarge = static fn () => new ApiException(413, 'FILE_TOO_LARGE', 'Photo trop lourde : 10 Mo au maximum.');
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            if ($request->request->count() === 0 && (int) $request->headers->get('Content-Length', '0') > 0) {
                throw $tooLarge(); // corps plus lourd que post_max_size : PHP vide le formulaire
            }
            if (!$required) {
                return null;
            }
            throw ApiException::validation(['file' => 'Ajoutez la photo de la preuve du versement.'], 'Ajoutez la photo de la preuve du versement.');
        }
        if (\in_array($file->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) || ($file->isValid() && $file->getSize() > self::MAX_BYTES)) {
            throw $tooLarge();
        }
        if (!$file->isValid()) {
            throw new ApiException(400, 'UPLOAD_INCOMPLETE', 'L’envoi de la photo a été interrompu. Réessayez.');
        }
        $original = (string) file_get_contents($file->getPathname());
        $mime = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($original) ?: '';
        $info = isset(self::MIME_EXTENSIONS[$mime]) ? @getimagesizefromstring($original) : false;
        if (!isset(self::MIME_EXTENSIONS[$mime]) || $info === false || !ImageLimits::accepts((int) $info[0], (int) $info[1])) {
            throw new ApiException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Envoyez une photo en JPEG, PNG ou WebP.');
        }
        $clean = ImageMetadataStripper::strip($original, $mime);
        if ($clean === null) {
            throw new ApiException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Cette photo est illisible : reprenez-la puis réessayez.');
        }

        return ['bytes' => $clean, 'mime' => $mime, 'extension' => self::MIME_EXTENSIONS[$mime]];
    }
}
