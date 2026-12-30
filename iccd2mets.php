#!/usr/bin/env php
<?php
/**
 * iccd2mets.php
 *
 * Converte schede catalografiche ICCD (file XML o archivi ZIP esportati da SIGECweb)
 * in pacchetti METS ECO-MiC 1.2 (profilo Minimum - Dominio ABAP)
 * secondo il mapping ufficiale IC-DP per le schede S, RA, D, OA.
 *
 * Requisiti: PHP >= 7.4 CLI con estensioni standard DOM e libxml (+ zip per input .zip).
 */

declare(strict_types=1);

const NS_METS       = 'http://www.loc.gov/METS/';
const NS_DCT        = 'http://purl.org/dc/terms/';
const NS_MIX        = 'http://www.loc.gov/mix/v20';
const NS_MODS       = 'http://www.loc.gov/mods/v3';
const NS_METSRIGHTS = 'http://cosimo.stanford.edu/sdr/metsrights/';
const NS_XLINK      = 'http://www.w3.org/1999/xlink';
const NS_XSI        = 'http://www.w3.org/2001/XMLSchema-instance';

const SCHEMA_LOCATION = 'http://www.loc.gov/METS/ http://www.loc.gov/standards/mets/mets.xsd '
    . 'http://www.loc.gov/mix/v20 http://www.loc.gov/standards/mix/mix20/mix20.xsd '
    . 'http://www.loc.gov/mods/v3 http://www.loc.gov/mods/v3/mods-3-7.xsd '
    . 'http://cosimo.stanford.edu/sdr/metsrights/ https://www.loc.gov/standards/rights/METSRights.xsd';

const TYPE_OF_RESOURCE_MAP = [
    'S'  => 'beni storici e artistici; stampe',
    'RA' => 'beni archeologici; reperti archeologici',
    'D'  => 'beni storici e artistici; disegni',
    'OA' => "beni storici e artistici; opere e oggetti d'arte",
];

const MIS_LABELS = [
    'MISU' => 'Unità',
    'MISA' => 'Altezza',
    'MISL' => 'Larghezza',
    'MISP' => 'Profondità',
    'MISD' => 'Diametro',
    'MISN' => 'Lunghezza',
    'MISS' => 'Spessore',
    'MISG' => 'Peso',
    'MISV' => 'Varie',
    'MISR' => 'Mancanza',
    'MIST' => 'Validità',
];

const MIF_LABELS = [
    'MIFU' => 'Unità foglio',
    'MIFA' => 'Altezza foglio',
    'MIFL' => 'Larghezza foglio',
    'MIFD' => 'Diametro foglio',
    'MIFV' => 'Validità foglio',
];

function printUsage(): void
{
    $help = <<<TXT
Uso:
  php iccd2mets.php [opzioni] <file_xml_o_zip_o_cartella> [...]

Opzioni:
  -o, --output-dir=<dir>            Cartella di output (default: ./output)
  --source=<codice>                 Valore per mods:recordContentSource (default: REG07-ABAP-001)
  --conservative-id=<id>            Forza mods:identifier[@type="conservativeId"] (default: tag ESC)
  --conservative-authority=<auth>   Valore conservativeIdAuthority (default: ESC)
  --custodian=<nome>                Nome ente per mets:agent ROLE="CUSTODIAN" (default: LDCN/CDGS)
  --custodian-email=<email>         Email contatto ente in rightsMD (default: info@cultura.gov.it)
  --creator=<nome>                  Nome ente per CREATOR/IPOWNER (default: Ministero della Cultura)
  --access-condition=<testo>        Valore accessCondition (default: "Nessuna restrizione")
  --omit-missing-dates              Omette originInfo se DTSI/DTSF sono assenti (es. schede 2.00)
  --skip-nr                         Esclude i valori "NR..." dai campi facoltativi (es. DESI)
  --no-dummy-files                  Omette techMD, fileSec e structMap (solo metsHdr + dmdSec + rightsMD)
  -h, --help                        Mostra questo messaggio

Esempi:
  php iccd2mets.php S_3.00_07_00410469.xml RA_2.00_07_00000242.xml -o ./output --source=REG07-ABAP-001
  php iccd2mets.php *.zip -o ./output --source=REG07-ABAP-001
  php iccd2mets.php ./pacchetti_sigec -o ./mets_output

TXT;
    fwrite(STDOUT, $help);
}

function parseCliArgs(array $argv): array
{
    $options = [
        'output_dir'             => './output',
        'source'                 => 'REG07-ABAP-001',
        'conservative_id'        => null,
        'conservative_authority' => 'ESC',
        'custodian'              => null,
        'custodian_email'        => 'info@cultura.gov.it',
        'creator'                => 'Ministero della Cultura',
        'access_condition'       => 'Nessuna restrizione',
        'omit_missing_dates'     => false,
        'skip_nr'                => false,
        'no_dummy_files'         => false,
        'help'                   => false,
    ];
    $inputs = [];

    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if ($arg === '-h' || $arg === '--help') {
            $options['help'] = true;
        } elseif ($arg === '-o' && isset($argv[$i + 1])) {
            $options['output_dir'] = $argv[++$i];
        } elseif (strpos($arg, '--output-dir=') === 0) {
            $options['output_dir'] = substr($arg, 13);
        } elseif (strpos($arg, '--source=') === 0) {
            $options['source'] = substr($arg, 9);
        } elseif (strpos($arg, '--conservative-id=') === 0) {
            $options['conservative_id'] = substr($arg, 18);
        } elseif (strpos($arg, '--conservative-authority=') === 0) {
            $options['conservative_authority'] = substr($arg, 25);
        } elseif (strpos($arg, '--custodian=') === 0) {
            $options['custodian'] = substr($arg, 12);
        } elseif (strpos($arg, '--custodian-email=') === 0) {
            $options['custodian_email'] = substr($arg, 18);
        } elseif (strpos($arg, '--creator=') === 0) {
            $options['creator'] = substr($arg, 10);
        } elseif (strpos($arg, '--access-condition=') === 0) {
            $options['access_condition'] = substr($arg, 19);
        } elseif ($arg === '--omit-missing-dates') {
            $options['omit_missing_dates'] = true;
        } elseif ($arg === '--skip-nr') {
            $options['skip_nr'] = true;
        } elseif ($arg === '--no-dummy-files') {
            $options['no_dummy_files'] = true;
        } elseif (strpos($arg, '-') === 0) {
            fwrite(STDERR, "[ERRORE] Opzione sconosciuta: {$arg}\n");
            exit(1);
        } else {
            $inputs[] = $arg;
        }
    }

    return [$options, $inputs];
}

function collectInputFiles(array $inputs): array
{
    $files = [];
    foreach ($inputs as $path) {
        if (strpbrk($path, '*?') !== false) {
            $matched = glob($path) ?: [];
            sort($matched);
            foreach ($matched as $m) {
                if (is_file($m)) {
                    $files[] = $m;
                }
            }
        } elseif (is_dir($path)) {
            $base = rtrim($path, '/\\') . DIRECTORY_SEPARATOR;
            $dirFiles = array_merge(
                glob($base . '*.xml') ?: [],
                glob($base . '*.XML') ?: [],
                glob($base . '*.zip') ?: [],
                glob($base . '*.ZIP') ?: []
            );
            sort($dirFiles);
            foreach ($dirFiles as $f) {
                if (is_file($f)) {
                    $files[] = $f;
                }
            }
        } elseif (is_file($path)) {
            $files[] = $path;
        } else {
            fwrite(STDERR, "[AVVISO] Percorso non trovato, ignorato: {$path}\n");
        }
    }
    return array_values(array_unique($files));
}

function extractXmlStringsFromZip(string $zipPath): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException("Estensione PHP 'zip' (ZipArchive) non abilitata per leggere: {$zipPath}");
    }

    $zip = new ZipArchive();
    $res = $zip->open($zipPath);
    if ($res !== true) {
        throw new RuntimeException("Impossibile aprire lo ZIP '{$zipPath}' (codice {$res})");
    }

    $xmlEntries = [];
    $siccdsEntries = [];

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entryName = $zip->getNameIndex($i);
        if ($entryName === false || substr($entryName, -1) === '/') {
            continue;
        }
        if (strtolower(pathinfo($entryName, PATHINFO_EXTENSION)) !== 'xml') {
            continue;
        }
        $base = strtolower(basename($entryName));
        if (preg_match('/^siccd[a-z0-9]*\.xml$/i', $base)) {
            $siccdsEntries[] = $entryName;
        } elseif ($base !== 'informa.xml' && $base !== 'immftan.xml') {
            $xmlEntries[] = $entryName;
        }
    }

    // Priorità a SICCDS.xml (export standard SIGECweb); fallback sugli altri XML presenti
    $candidates = !empty($siccdsEntries) ? $siccdsEntries : $xmlEntries;
    $results = [];

    foreach ($candidates as $entryName) {
        $content = $zip->getFromName($entryName);
        if ($content !== false && $content !== '') {
            $results[] = [
                'label'   => "{$zipPath}!{$entryName}",
                'content' => $content,
            ];
        }
    }

    $zip->close();
    return $results;
}

function xpFirst(DOMXPath $xp, string $expr, DOMNode $context): string
{
    $nodes = $xp->query($expr, $context);
    if ($nodes === false || $nodes->length === 0) {
        return '';
    }
    return trim((string) $nodes->item(0)->textContent);
}

function xpAll(DOMXPath $xp, string $expr, DOMNode $context): array
{
    $nodes = $xp->query($expr, $context);
    $out = [];
    if ($nodes === false) {
        return $out;
    }
    foreach ($nodes as $n) {
        $val = trim((string) $n->textContent);
        if ($val !== '') {
            $out[] = $val;
        }
    }
    return $out;
}

function isNrValue(string $val): bool
{
    return (bool) preg_match('/^NR(\s|$|\()/i', trim($val));
}

function joinNonEmpty(array $parts, string $separator = ' '): string
{
    $clean = [];
    foreach ($parts as $p) {
        $p = trim((string) $p);
        if ($p !== '') {
            $clean[] = $p;
        }
    }
    return implode($separator, $clean);
}

function buildExtent(DOMXPath $xp, DOMElement $scheda, string $tsk): string
{
    $segments = [];

    // 1. QNT (previsto in mapping per S, D, OA)
    if (in_array($tsk, ['S', 'D', 'OA'], true)) {
        $qntVal = '';
        foreach (['./OG/QNT/QNTN', './MT/QNT/QNTN', './OG/QNT/QNTS', './MT/QNT/QNTS', './OG/QNT/QNTR', './MT/QNT/QNTR'] as $path) {
            $val = xpFirst($xp, $path, $scheda);
            if ($val !== '') {
                $qntVal = $val;
                break;
            }
        }
        if ($qntVal !== '') {
            $segments[] = 'Quantità: ' . $qntVal;
        }
    }

    // 2. MIS (ripetibile, concatenato con "; ", sottocampi con ", ")
    $misNodes = $xp->query('./MT/MIS', $scheda);
    if ($misNodes !== false) {
        foreach ($misNodes as $misNode) {
            $misParts = [];
            foreach (MIS_LABELS as $tag => $label) {
                $val = xpFirst($xp, './' . $tag, $misNode);
                if ($val !== '') {
                    $misParts[] = "{$label}: {$val}";
                }
            }
            if (!empty($misParts)) {
                $segments[] = implode(', ', $misParts);
            }
        }
    }

    // 3. MIF (se presente, previsto in mapping S)
    if ($tsk === 'S') {
        $mifNodes = $xp->query('./MT/MIF', $scheda);
        if ($mifNodes !== false) {
            foreach ($mifNodes as $mifNode) {
                $mifParts = [];
                foreach (MIF_LABELS as $tag => $label) {
                    $val = xpFirst($xp, './' . $tag, $mifNode);
                    if ($val !== '') {
                        $mifParts[] = "{$label}: {$val}";
                    }
                }
                if (!empty($mifParts)) {
                    $segments[] = implode(', ', $mifParts);
                }
            }
        }
    }

    // 4. FMR (previsto in mapping S, D, OA)
    if (in_array($tsk, ['S', 'D', 'OA'], true)) {
        $fmrValues = xpAll($xp, './MT/FMR', $scheda);
        foreach ($fmrValues as $fmr) {
            $segments[] = 'Formato: ' . $fmr;
        }
    }

    return implode('; ', $segments);
}

function addEl(DOMDocument $doc, DOMElement $parent, string $ns, string $qname, ?string $value = null, array $attrs = []): DOMElement
{
    $el = $doc->createElementNS($ns, $qname);
    if ($value !== null && $value !== '') {
        $el->appendChild($doc->createTextNode($value));
    }
    foreach ($attrs as $k => $v) {
        $el->setAttribute($k, (string) $v);
    }
    $parent->appendChild($el);
    return $el;
}

function buildMixTechMd(DOMDocument $doc, DOMElement $amdSec, string $techId, string $formatName, string $compression, string $isoNow): void
{
    $techMD  = addEl($doc, $amdSec, NS_METS, 'mets:techMD', null, ['ID' => $techId]);
    $mdWrap  = addEl($doc, $techMD, NS_METS, 'mets:mdWrap', null, ['MDTYPE' => 'NISOIMG']);
    $xmlData = addEl($doc, $mdWrap, NS_METS, 'mets:xmlData');
    $mix     = addEl($doc, $xmlData, NS_MIX, 'mix:mix');

    $bdo = addEl($doc, $mix, NS_MIX, 'mix:BasicDigitalObjectInformation');
    $oid = addEl($doc, $bdo, NS_MIX, 'mix:ObjectIdentifier');
    addEl($doc, $oid, NS_MIX, 'mix:objectIdentifierType', 'JHOVE');
    $fd = addEl($doc, $bdo, NS_MIX, 'mix:FormatDesignation');
    addEl($doc, $fd, NS_MIX, 'mix:formatName', $formatName);
    addEl($doc, $bdo, NS_MIX, 'mix:byteOrder', $formatName === 'image/tiff' ? 'little endian' : 'big endian');
    $comp = addEl($doc, $bdo, NS_MIX, 'mix:Compression');
    addEl($doc, $comp, NS_MIX, 'mix:compressionScheme', $compression);

    $bii = addEl($doc, $mix, NS_MIX, 'mix:BasicImageInformation');
    $bic = addEl($doc, $bii, NS_MIX, 'mix:BasicImageCharacteristics');
    addEl($doc, $bic, NS_MIX, 'mix:imageWidth', '4000');
    addEl($doc, $bic, NS_MIX, 'mix:imageHeight', '3000');
    $pi = addEl($doc, $bic, NS_MIX, 'mix:PhotometricInterpretation');
    if ($formatName === 'image/jpeg') {
        $cp  = addEl($doc, $pi, NS_MIX, 'mix:ColorProfile');
        $icc = addEl($doc, $cp, NS_MIX, 'mix:IccProfile');
        addEl($doc, $icc, NS_MIX, 'mix:iccProfileName', 'sRGB IEC61966-2.1');
    } else {
        addEl($doc, $pi, NS_MIX, 'mix:colorSpace', 'RGB');
    }

    $icm = addEl($doc, $mix, NS_MIX, 'mix:ImageCaptureMetadata');
    $gci = addEl($doc, $icm, NS_MIX, 'mix:GeneralCaptureInformation');
    addEl($doc, $gci, NS_MIX, 'mix:dateTimeCreated', $isoNow);
    addEl($doc, $gci, NS_MIX, 'mix:imageProducer', 'Segnaposto esempio digitalizzazione');

    $iam = addEl($doc, $mix, NS_MIX, 'mix:ImageAssessmentMetadata');
    $sm  = addEl($doc, $iam, NS_MIX, 'mix:SpatialMetrics');
    addEl($doc, $sm, NS_MIX, 'mix:samplingFrequencyUnit', 'in.');
    $xs = addEl($doc, $sm, NS_MIX, 'mix:xSamplingFrequency');
    addEl($doc, $xs, NS_MIX, 'mix:numerator', '300');
    $ys = addEl($doc, $sm, NS_MIX, 'mix:ySamplingFrequency');
    addEl($doc, $ys, NS_MIX, 'mix:numerator', '300');

    $ice = addEl($doc, $iam, NS_MIX, 'mix:ImageColorEncoding');
    $bps = addEl($doc, $ice, NS_MIX, 'mix:BitsPerSample');
    addEl($doc, $bps, NS_MIX, 'mix:bitsPerSampleValue', '8');
    addEl($doc, $bps, NS_MIX, 'mix:bitsPerSampleValue', '8');
    addEl($doc, $bps, NS_MIX, 'mix:bitsPerSampleValue', '8');
    addEl($doc, $bps, NS_MIX, 'mix:bitsPerSampleUnit', 'integer');
    addEl($doc, $ice, NS_MIX, 'mix:samplesPerPixel', '3');
}

function convertSchedaToMets(DOMXPath $xp, DOMElement $scheda, array $options, string $sourceLabel): array
{
    $tsk = strtoupper(xpFirst($xp, './CD/TSK', $scheda));
    if (!isset(TYPE_OF_RESOURCE_MAP[$tsk])) {
        throw new RuntimeException("Tipo scheda TSK='{$tsk}' non supportato (supportati: S, RA, D, OA) in {$sourceLabel}");
    }

    // Identificativi
    $nctr = xpFirst($xp, './CD/NCT/NCTR', $scheda);
    $nctn = xpFirst($xp, './CD/NCT/NCTN', $scheda);
    $ncts = xpFirst($xp, './CD/NCT/NCTS', $scheda);
    $rvel = xpFirst($xp, './/RVEL', $scheda);

    $logicalId = str_replace(' ', '', $nctr . $nctn . $ncts);
    if ($rvel !== '') {
        $logicalId .= '-' . str_replace(' ', '-', $rvel);
    }
    if ($logicalId === '') {
        throw new RuntimeException("Impossibile determinare logicalId (NCTR/NCTN/NCTS) in {$sourceLabel}");
    }

    $esc = xpFirst($xp, './CD/ESC', $scheda);
    $conservativeId = ($options['conservative_id'] !== null && $options['conservative_id'] !== '')
        ? $options['conservative_id']
        : $esc;
    $conservativeAuth = $options['conservative_authority'];

    if ($conservativeId === '') {
        throw new RuntimeException("Impossibile determinare conservativeId (ESC assente e --conservative-id non specificato) in {$sourceLabel}");
    }

    // Ente conservatore / Custodian
    $custodian = $options['custodian'];
    if ($custodian === null || $custodian === '') {
        $ldcn = xpFirst($xp, './LC/LDC/LDCN', $scheda);
        $cdgs = xpFirst($xp, './TU/CDG/CDGS', $scheda);
        $custodian = $ldcn !== '' ? $ldcn : ($cdgs !== '' ? $cdgs : $conservativeId);
    }

    $nowIso = date('Y-m-d\TH:i:s');
    $safeBaseId = preg_replace('/[^A-Za-z0-9._-]/', '_', "{$conservativeId}_{$logicalId}");

    // Creazione DOM METS
    $doc = new DOMDocument('1.0', 'UTF-8');
    $doc->preserveWhiteSpace = false;
    $doc->formatOutput = true;

    $mets = $doc->createElementNS(NS_METS, 'mets:mets');
    $mets->setAttribute('PROFILE', 'METS ECO-MiC 1.2');
    $mets->setAttribute('OBJID', 'METS_' . $safeBaseId);
    $mets->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dct', NS_DCT);
    $mets->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:mix', NS_MIX);
    $mets->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:mods', NS_MODS);
    $mets->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:metsrights', NS_METSRIGHTS);
    $mets->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xlink', NS_XLINK);
    $mets->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', NS_XSI);
    $mets->setAttributeNS(NS_XSI, 'xsi:schemaLocation', SCHEMA_LOCATION);
    $doc->appendChild($mets);

    // 1. metsHdr
    $metsHdr = addEl($doc, $mets, NS_METS, 'mets:metsHdr', null, [
        'ID'           => 'ID_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $logicalId),
        'CREATEDATE'   => $nowIso,
        'LASTMODDATE'  => $nowIso,
        'RECORDSTATUS' => 'COMPLETE',
    ]);
    $aCreator = addEl($doc, $metsHdr, NS_METS, 'mets:agent', null, ['ROLE' => 'CREATOR', 'TYPE' => 'ORGANIZATION']);
    addEl($doc, $aCreator, NS_METS, 'mets:name', $options['creator']);
    $aCustodian = addEl($doc, $metsHdr, NS_METS, 'mets:agent', null, ['ROLE' => 'CUSTODIAN', 'TYPE' => 'ORGANIZATION']);
    addEl($doc, $aCustodian, NS_METS, 'mets:name', $custodian);
    $aIpOwner = addEl($doc, $metsHdr, NS_METS, 'mets:agent', null, ['ROLE' => 'IPOWNER', 'TYPE' => 'ORGANIZATION']);
    addEl($doc, $aIpOwner, NS_METS, 'mets:name', $options['creator']);

    // 2. dmdSec (MODS - ECOMIC 1.2 Minimum)
    $dmdSec  = addEl($doc, $mets, NS_METS, 'mets:dmdSec', null, ['ID' => 'DMD01', 'STATUS' => 'minimum']);
    $mdWrap  = addEl($doc, $dmdSec, NS_METS, 'mets:mdWrap', null, ['MDTYPE' => 'MODS']);
    $xmlData = addEl($doc, $mdWrap, NS_METS, 'mets:xmlData');
    $mods    = addEl($doc, $xmlData, NS_MODS, 'mods:mods');

    // Identifiers
    addEl($doc, $mods, NS_MODS, 'mods:identifier', $logicalId, ['type' => 'logicalId']);
    addEl($doc, $mods, NS_MODS, 'mods:identifier', $conservativeId, ['type' => 'conservativeId']);
    addEl($doc, $mods, NS_MODS, 'mods:identifier', $conservativeAuth, ['type' => 'conservativeIdAuthority']);
    addEl($doc, $mods, NS_MODS, 'mods:identifier', 'representation', ['type' => 'relationId']);

    // recordInfo
    $recInfo = addEl($doc, $mods, NS_MODS, 'mods:recordInfo');
    addEl($doc, $recInfo, NS_MODS, 'mods:recordContentSource', $options['source']);

    // typeOfResource
    addEl($doc, $mods, NS_MODS, 'mods:typeOfResource', TYPE_OF_RESOURCE_MAP[$tsk], ['authority' => 'ICCD_pregresso']);

    // genre (OGTD OGTT)
    $ogtd = xpFirst($xp, './OG/OGT/OGTD', $scheda);
    $ogtt = xpFirst($xp, './OG/OGT/OGTT', $scheda);
    $genreVal = joinNonEmpty([$ogtd, $ogtt], ' ');
    if ($genreVal !== '') {
        addEl($doc, $mods, NS_MODS, 'mods:genre', $genreVal, ['authority' => 'ICCD_pregresso']);
    }

    // titleInfo/title (ordine rigoroso di priorità per tipo scheda)
    $ogtn = xpFirst($xp, './OG/OGT/OGTN', $scheda);
    $sgtt = xpFirst($xp, './OG/SGT/SGTT', $scheda);
    $sgtp = xpFirst($xp, './OG/SGT/SGTP', $scheda);

    $titleVal = '';
    if ($tsk === 'S') {
        if ($sgtt !== '') {
            $titleVal = $sgtt;
        } elseif ($sgtp !== '') {
            $titleVal = $sgtp;
        } else {
            $titleVal = $genreVal;
            fwrite(STDERR, "[AVVISO] Scheda S {$logicalId}: SGTT e SGTP assenti, usato fallback OGTD/OGTT.\n");
        }
    } else {
        // RA, D, OA
        if ($ogtn !== '') {
            $titleVal = $ogtn;
        } elseif ($sgtt !== '') {
            $titleVal = $sgtt;
        } else {
            $titleVal = $genreVal;
        }
    }
    if ($titleVal !== '') {
        $titleInfo = addEl($doc, $mods, NS_MODS, 'mods:titleInfo');
        addEl($doc, $titleInfo, NS_MODS, 'mods:title', $titleVal);
    }

    // accessCondition (ECOMIC 1.2 Minimum: Facoltativo)
    if ($options['access_condition'] !== '') {
        addEl($doc, $mods, NS_MODS, 'mods:accessCondition', $options['access_condition'], ['type' => 'restriction on access']);
    }

    // name (AUTN, AUTA, AUTR)
    $autNodes = $xp->query('./AU/AUT', $scheda);
    if ($autNodes !== false) {
        foreach ($autNodes as $autNode) {
            $autn = xpFirst($xp, './AUTN', $autNode);
            $auta = xpFirst($xp, './AUTA', $autNode);
            $autr = xpFirst($xp, './AUTR', $autNode);
            if ($autn === '' && $auta === '' && $autr === '') {
                continue;
            }
            $nameEl = addEl($doc, $mods, NS_MODS, 'mods:name', null, ['type' => 'personal']);
            if ($autn !== '') {
                addEl($doc, $nameEl, NS_MODS, 'mods:namePart', $autn);
            }
            if ($auta !== '') {
                addEl($doc, $nameEl, NS_MODS, 'mods:namePart', $auta, ['type' => 'date']);
            }
            if ($autr !== '') {
                $roleEl = addEl($doc, $nameEl, NS_MODS, 'mods:role');
                addEl($doc, $roleEl, NS_MODS, 'mods:roleTerm', $autr, ['type' => 'text']);
            }
        }
    }

    // originInfo/dateCreated @point (DTSI, DTSF)
    $dtsi = xpFirst($xp, './DT/DTS/DTSI', $scheda);
    $dtsf = xpFirst($xp, './DT/DTS/DTSF', $scheda);
    if ($dtsi !== '' || $dtsf !== '') {
        $originInfo = addEl($doc, $mods, NS_MODS, 'mods:originInfo');
        if ($dtsi !== '') {
            addEl($doc, $originInfo, NS_MODS, 'mods:dateCreated', $dtsi, ['point' => 'start']);
        }
        if ($dtsf !== '') {
            addEl($doc, $originInfo, NS_MODS, 'mods:dateCreated', $dtsf, ['point' => 'end']);
        }
    } else {
        $dtzg = xpFirst($xp, './DT/DTZ/DTZG', $scheda);
        if (!$options['omit_missing_dates']) {
            $fallbackDate = $dtzg !== '' ? $dtzg : 'NR';
            $originInfo = addEl($doc, $mods, NS_MODS, 'mods:originInfo');
            addEl($doc, $originInfo, NS_MODS, 'mods:dateCreated', $fallbackDate, ['point' => 'start']);
            addEl($doc, $originInfo, NS_MODS, 'mods:dateCreated', $fallbackDate, ['point' => 'end']);
            fwrite(STDERR, "[AVVISO] Scheda {$tsk} {$logicalId}: DTSI/DTSF assenti, inserito fallback DTZG='{$fallbackDate}' in dateCreated.\n");
        } else {
            fwrite(STDERR, "[AVVISO] Scheda {$tsk} {$logicalId}: DTSI/DTSF assenti, originInfo omesso (--omit-missing-dates).\n");
        }
    }

    // physicalDescription (form, form[@type="technique"], extent)
    $formVal   = ($tsk === 'S') ? joinNonEmpty([$ogtd, $ogtt], ' ') : $ogtd;
    $mtcList   = xpAll($xp, './MT/MTC', $scheda);
    $extentVal = buildExtent($xp, $scheda, $tsk);

    if ($formVal !== '' || !empty($mtcList) || $extentVal !== '') {
        $phys = addEl($doc, $mods, NS_MODS, 'mods:physicalDescription');
        if ($formVal !== '') {
            addEl($doc, $phys, NS_MODS, 'mods:form', $formVal);
        }
        foreach ($mtcList as $mtc) {
            addEl($doc, $phys, NS_MODS, 'mods:form', $mtc, ['type' => 'technique']);
        }
        if ($extentVal !== '') {
            addEl($doc, $phys, NS_MODS, 'mods:extent', $extentVal);
        }
    }

    // subject/topic (SGTI, e ROFS per D)
    $topics = xpAll($xp, './OG/SGT/SGTI', $scheda);
    if ($tsk === 'D') {
        $topics = array_merge($topics, xpAll($xp, './/ROFS', $scheda));
    }
    foreach ($topics as $topic) {
        if ($options['skip_nr'] && isNrValue($topic)) {
            continue;
        }
        $subj = addEl($doc, $mods, NS_MODS, 'mods:subject');
        addEl($doc, $subj, NS_MODS, 'mods:topic', $topic);
    }

    // classification (DESI)
    $classifications = xpAll($xp, './DA/DES/DESI', $scheda);
    foreach ($classifications as $desi) {
        if ($options['skip_nr'] && isNrValue($desi)) {
            continue;
        }
        addEl($doc, $mods, NS_MODS, 'mods:classification', $desi);
    }

    // 3. amdSec (techMD + rightsMD)
    $amdSec = addEl($doc, $mets, NS_METS, 'mets:amdSec', null, ['ID' => 'AMD1']);

    $tdJpegId = "TD_JPEG_{$safeBaseId}_0001";
    $tdTiffId = "TD_TIFF_{$safeBaseId}_0001";

    if (!$options['no_dummy_files']) {
        buildMixTechMd($doc, $amdSec, $tdJpegId, 'image/jpeg', 'JPEG', $nowIso);
        buildMixTechMd($doc, $amdSec, $tdTiffId, 'image/tiff', 'Uncompressed', $nowIso);
    }

    // rightsMD BCS
    $rightsBcs = addEl($doc, $amdSec, NS_METS, 'mets:rightsMD', null, ['ID' => 'BCS']);
    $rWrap1    = addEl($doc, $rightsBcs, NS_METS, 'mets:mdWrap', null, [
        'LABEL'    => 'Rights Metadata',
        'MDTYPE'   => 'METSRIGHTS',
        'MIMETYPE' => 'text/xml',
    ]);
    $rData1    = addEl($doc, $rWrap1, NS_METS, 'mets:xmlData');
    $rDecl     = addEl($doc, $rData1, NS_METSRIGHTS, 'metsrights:RightsDeclarationMD');
    $rh1       = addEl($doc, $rDecl, NS_METSRIGHTS, 'metsrights:RightsHolder', null, ['RIGHTSHOLDERID' => 'MiC']);
    addEl($doc, $rh1, NS_METSRIGHTS, 'metsrights:RightsHolderName', $options['creator']);
    $rh2       = addEl($doc, $rDecl, NS_METSRIGHTS, 'metsrights:RightsHolder', null, ['RIGHTSHOLDERID' => $conservativeId]);
    addEl($doc, $rh2, NS_METSRIGHTS, 'metsrights:RightsHolderName', $custodian);
    $rhc       = addEl($doc, $rh2, NS_METSRIGHTS, 'metsrights:RightsHolderContact');
    addEl($doc, $rhc, NS_METSRIGHTS, 'metsrights:RightsHolderContactEmail', $options['custodian_email']);
    $ctx       = addEl($doc, $rDecl, NS_METSRIGHTS, 'metsrights:Context', null, [
        'CONTEXTCLASS'     => 'OTHER',
        'OTHERCONTEXTTYPE' => 'Standard-IPAC',
        'CONTEXTID'        => 'IPAC-PDP-001',
    ]);
    addEl($doc, $ctx, NS_METSRIGHTS, 'metsrights:UserName', 'Standard-IPAC');

    // rightsMD DCTrights
    $rightsDct = addEl($doc, $amdSec, NS_METS, 'mets:rightsMD', null, ['ID' => 'DCTrights']);
    $rWrap2    = addEl($doc, $rightsDct, NS_METS, 'mets:mdWrap', null, [
        'MDTYPE'   => 'DC',
        'MIMETYPE' => 'text/xml',
        'LABEL'    => 'DCT Rights Metadata',
    ]);
    $rData2    = addEl($doc, $rWrap2, NS_METS, 'mets:xmlData');
    addEl($doc, $rData2, NS_DCT, 'dct:license', 'https://w3id.org/italia/controlled-vocabulary/licenses/B117_BCS');
    addEl($doc, $rData2, NS_DCT, 'dct:rights', 'http://rightsstatements.org/vocab/NoC-OKLR/1.0/');

    // 4. fileSec & 5. structMap
    if (!$options['no_dummy_files']) {
        $tiffFileId = "TIFF_{$safeBaseId}_0001";
        $jpegFileId = "JPEG_{$safeBaseId}_0001";

        $fileSec     = addEl($doc, $mets, NS_METS, 'mets:fileSec');
        $fgInternal  = addEl($doc, $fileSec, NS_METS, 'mets:fileGrp', null, ['ID' => 'FILEGRP_INTERNAL', 'USE' => 'INTERNAL']);
        $fgText      = addEl($doc, $fgInternal, NS_METS, 'mets:fileGrp', null, ['ID' => 'FILEGRP_TEXT', 'USE' => 'TEXT']);

        $fgArchive   = addEl($doc, $fgText, NS_METS, 'mets:fileGrp', null, ['ID' => 'FILEGRP_ARCHIVE', 'USE' => 'ARCHIVE']);
        $fTiff       = addEl($doc, $fgArchive, NS_METS, 'mets:file', null, [
            'ADMID'        => $tdTiffId,
            'CHECKSUM'     => md5($tiffFileId),
            'CHECKSUMTYPE' => 'MD5',
            'ID'           => $tiffFileId,
            'MIMETYPE'     => 'image/tiff',
            'SEQ'          => '1',
            'SIZE'         => '36000000',
        ]);
        addEl($doc, $fTiff, NS_METS, 'mets:FLocat', null, [
            'LOCTYPE'    => 'URL',
            'xlink:href' => "./TIFF/{$safeBaseId}_0001.tif",
        ]);

        $fgHigh      = addEl($doc, $fgText, NS_METS, 'mets:fileGrp', null, ['ID' => 'FILEGRP_HIGH', 'USE' => 'HIGH']);
        $fJpeg       = addEl($doc, $fgHigh, NS_METS, 'mets:file', null, [
            'ADMID'        => $tdJpegId,
            'CHECKSUM'     => md5($jpegFileId),
            'CHECKSUMTYPE' => 'MD5',
            'ID'           => $jpegFileId,
            'MIMETYPE'     => 'image/jpeg',
            'SEQ'          => '1',
            'SIZE'         => '4500000',
        ]);
        addEl($doc, $fJpeg, NS_METS, 'mets:FLocat', null, [
            'LOCTYPE'    => 'URL',
            'xlink:href' => "./JPEG300/{$safeBaseId}_0001.jpg",
        ]);

        // structMap
        $structMap = addEl($doc, $mets, NS_METS, 'mets:structMap', null, ['TYPE' => 'PHYSICAL']);
        $divFolder = addEl($doc, $structMap, NS_METS, 'mets:div', null, [
            'DMDID' => 'DMD01',
            'TYPE'  => 'FOLDER',
        ]);
        $ftan = xpFirst($xp, './DO/FTA/FTAN', $scheda);
        $label = ($ftan !== '' && !isNrValue($ftan)) ? "Vista 1 ({$ftan})" : 'Vista 1';
        $divFile = addEl($doc, $divFolder, NS_METS, 'mets:div', null, [
            'ID'    => "DO_{$safeBaseId}_0001",
            'LABEL' => $label,
            'ORDER' => '1',
            'TYPE'  => 'FILE',
        ]);
        addEl($doc, $divFile, NS_METS, 'mets:fptr', null, ['FILEID' => $tiffFileId]);
        addEl($doc, $divFile, NS_METS, 'mets:fptr', null, ['FILEID' => $jpegFileId]);
    }

    $outFilename = "{$safeBaseId}_MINIMUM.xml";
    return [$outFilename, $doc->saveXML()];
}

function processXmlPayload(string $xmlContent, string $sourceLabel, array $options, string $outDir): int
{
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    if (!$dom->loadXML($xmlContent)) {
        fwrite(STDERR, "[ERRORE] XML non valido: {$sourceLabel}\n");
        foreach (libxml_get_errors() as $err) {
            fwrite(STDERR, "  -> {$err->message}");
        }
        libxml_clear_errors();
        return 0;
    }
    libxml_clear_errors();

    $xp = new DOMXPath($dom);
    $schede = $xp->query('/csm_root/schede/scheda');
    if ($schede === false || $schede->length === 0) {
        fwrite(STDERR, "[AVVISO] Nessun nodo /csm_root/schede/scheda trovato in {$sourceLabel}\n");
        return 0;
    }

    $count = 0;
    foreach ($schede as $scheda) {
        if (!$scheda instanceof DOMElement) {
            continue;
        }
        try {
            [$outFilename, $outXml] = convertSchedaToMets($xp, $scheda, $options, $sourceLabel);
            $outPath = $outDir . DIRECTORY_SEPARATOR . $outFilename;
            file_put_contents($outPath, $outXml);
            fwrite(STDOUT, "[OK] {$sourceLabel} -> {$outPath}\n");
            $count++;
        } catch (Throwable $e) {
            fwrite(STDERR, "[ERRORE] {$sourceLabel}: {$e->getMessage()}\n");
        }
    }
    return $count;
}

// --- MAIN ---
[$options, $inputs] = parseCliArgs($argv);

if ($options['help'] || empty($inputs)) {
    printUsage();
    exit($options['help'] ? 0 : 1);
}

$inputFiles = collectInputFiles($inputs);
if (empty($inputFiles)) {
    fwrite(STDERR, "[ERRORE] Nessun file XML o ZIP valido trovato.\n");
    exit(1);
}

$outDir = rtrim($options['output_dir'], '/\\');
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "[ERRORE] Impossibile creare la cartella di output: {$outDir}\n");
    exit(1);
}

$generated = 0;
foreach ($inputFiles as $file) {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if ($ext === 'zip') {
        try {
            $entries = extractXmlStringsFromZip($file);
            if (empty($entries)) {
                fwrite(STDERR, "[AVVISO] Nessun file XML trovato dentro lo ZIP: {$file}\n");
                continue;
            }
            foreach ($entries as $entry) {
                $generated += processXmlPayload($entry['content'], $entry['label'], $options, $outDir);
            }
        } catch (Throwable $e) {
            fwrite(STDERR, "[ERRORE] {$file}: {$e->getMessage()}\n");
        }
    } else {
        $content = file_get_contents($file);
        if ($content === false) {
            fwrite(STDERR, "[ERRORE] Impossibile leggere il file: {$file}\n");
            continue;
        }
        $generated += processXmlPayload($content, $file, $options, $outDir);
    }
}

fwrite(STDOUT, "Completato. File METS ECO-MiC generati: {$generated}\n");