# iccd-to-mets-ecomic

Tool CLI in PHP puro (zero dipendenze esterne) per convertire schede catalografiche **ICCD XML** esportate da **SIGECweb** (normative 2.00 e 3.00) in file **METS ECO-MiC 1.2 (profilo Minimum – Dominio ABAP)** conformi al mapping ufficiale IC-DP.

## Tipologie di schede supportate

* **S** – Stampe (`beni storici e artistici; stampe`)
* **RA** – Reperti Archeologici (`beni archeologici; reperti archeologici`)
* **D** – Disegni (`beni storici e artistici; disegni`)
* **OA** – Opere e Oggetti d'Arte (`beni storici e artistici; opere e oggetti d'arte`)

## Requisiti

* PHP **>= 7.4** (consigliato PHP 8.x) da riga di comando (CLI)
* Estensioni PHP standard `dom` e `libxml` (attive di default)

## Utilizzo rapido

Convertire uno o più file XML esportati da SIGECweb:

```bash
php iccd2mets.php S_3.00_07_00410469.xml RA_2.00_07_00000242.xml D_3.00_07_00280133.xml OA_3.00_07_00024318.xml -o ./output --source=REG07-ABAP-001
```

Oppure convertire tutti i file `.xml` contenuti in una cartella:

```bash
php iccd2mets.php ./input_sigec -o ./output --source=REG07-ABAP-001
```

# Direttamente dai pacchetti .zip esportati da SIGECweb (estrae SICCDS.xml):

```bash
php iccd2mets.php *.zip -o ./output --source=REG07-ABAP-001
```

### Opzioni disponibili

| Opzione | Descrizione | Default |
|---|---|---|
| `-o`, `--output-dir=<dir>` | Cartella in cui salvare i file METS generati | `./output` |
| `--source=<codice>` | Codice per `mods:recordContentSource` (es. `REG07-ABAP-001` o `SCN-ABAP-001`) | `REG07-ABAP-001` |
| `--conservative-id=<id>` | Forza il valore di `mods:identifier[@type="conservativeId"]` | Tag `<ESC>` della scheda |
| `--conservative-authority=<auth>` | Valore per `conservativeIdAuthority` (es. `ESC` o `ISIL`) | `ESC` |
| `--custodian=<nome>` | Ente per `mets:agent[@ROLE="CUSTODIAN"]` | Tag `<LDCN>` o `<CDGS>` |
| `--custodian-email=<email>` | Email contatto dell'ente in `rightsMD` | `info@cultura.gov.it` |
| `--creator=<nome>` | Ente per `CREATOR` e `IPOWNER` in `metsHdr` | `Ministero della Cultura` |
| `--access-condition=<testo>` | Testo per `mods:accessCondition[@type="restriction on access"]` | `Nessuna restrizione` |
| `--omit-missing-dates` | Omette `<mods:originInfo>` se `<DTSI>`/`<DTSF>` sono assenti (es. schede 2.00) | Disattivo (fallback su `DTZG`) |
| `--skip-nr` | Esclude valori `NR` / `NR (recupero pregresso)` da `topic` e `classification` | Disattivo |
| `--no-dummy-files` | Non genera i blocchi segnaposto `techMD`, `fileSec` e `structMap` | Disattivo |
| `-h`, `--help` | Mostra la guida a terminale | - |

## Regole di mapping applicate (ECOMIC 1.2 Minimum)

* **`typeOfResource` / `genre`**: compilati con attributo `authority="ICCD_pregresso"` secondo la tabella IC-DP per ciascun `TSK`.
* **`identifier[@type="logicalId"]`**: concatenazione senza spazi `NCTRNCTNNCTS` + eventuale `-RVEL` (spazi sostituiti da `-`).
* **`titleInfo/title`**: applica la cascata di priorità per tipologia (`SGTT` → `SGTP` per `S`; `OGTN` → `SGTT` → `OGTD OGTT` per `RA`, `D`, `OA`).
* **`physicalDescription/extent`**: concatenazione in stringa unica con separatore `; ` tra blocchi (`Quantità`, `MIS`, `MIF`, `Formato`) e `, ` tra i sottocampi secondo `TABELLA EXTENT`.
* **`amdSec` / `fileSec` / `structMap`**: in assenza di immagini master locali, lo script genera una struttura di riferimento conforme al profilo `METS ECO-MiC 1.2` (NISO MIX 2.0, METSRights + DCTERMS, `FILEGRP_ARCHIVE` + `FILEGRP_HIGH`, `structMap PHYSICAL`).

## Comandi per caricare su GitHub

```bash
git init
git add iccd2mets.php README.md
git commit -m "Prima release convertitore ICCD XML -> METS ECO-MiC 1.2 Minimum (ABAP)"
git branch -M main
git remote add origin https://github.com/<TUO-UTENTE>/iccd-to-mets-ecomic.git
git push -u origin main
```
