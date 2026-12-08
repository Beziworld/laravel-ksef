<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Support;

use DOMDocument;

/**
 * Unsigned AuthTokenRequest document used by the XAdES authentication.
 *
 * The document names the challenge, the context the application acts for and
 * how KSeF identifies the signer: by the identifier stored in the
 * certificate subject (certificateSubject) or by the SHA-256 fingerprint of
 * the certificate (certificateFingerprint).
 */
final class AuthTokenRequest
{
    public const string NAMESPACE = 'http://ksef.mf.gov.pl/auth/token/2.0';

    public const string SUBJECT_CERTIFICATE = 'certificateSubject';

    public const string SUBJECT_FINGERPRINT = 'certificateFingerprint';

    /**
     * @param 'Nip'|'InternalId'|'NipVatUe'|'PeppolId' $contextType
     */
    public static function xml(string $challenge, string $contextValue, string $subjectIdentifierType = self::SUBJECT_CERTIFICATE, string $contextType = 'Nip'): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $root = $dom->createElementNS(self::NAMESPACE, 'AuthTokenRequest');
        $dom->appendChild($root);

        $root->appendChild($dom->createElementNS(self::NAMESPACE, 'Challenge'))->appendChild($dom->createTextNode($challenge));
        $context = $root->appendChild($dom->createElementNS(self::NAMESPACE, 'ContextIdentifier'));
        $context->appendChild($dom->createElementNS(self::NAMESPACE, $contextType))->appendChild($dom->createTextNode($contextValue));
        $root->appendChild($dom->createElementNS(self::NAMESPACE, 'SubjectIdentifierType'))->appendChild($dom->createTextNode($subjectIdentifierType));

        return (string) $dom->saveXML();
    }
}
