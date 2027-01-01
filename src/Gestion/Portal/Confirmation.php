<?php

namespace App\Gestion\Portal;

/**
 * Réponse de l'autre partie à une marchandise ou à un versement (espace fournisseurs et partenaires, 01/01/2027).
 *
 *  - `pending` : en attente de sa réponse ;
 *  - `confirmed` : « C'est exact » (marchandise) ou « J'ai reçu » (versement) ;
 *  - `disputed` : « Ce n'est pas exact » / « Je n'ai pas reçu », avec une note.
 * null : rien à confirmer (enregistré avant l'ouverture de l'espace, ou versement reçu par DR Choco elle-même).
 */
final class Confirmation
{
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const DISPUTED = 'disputed';

    public const NOTE_MIN = 3;
    public const NOTE_MAX = 300;
    /** Rappel à l'autre partie quand elle n'a pas répondu au bout de 3 jours (une fois). */
    public const REMIND_AFTER_DAYS = 3;
}
