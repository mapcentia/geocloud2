.. _openid:

#################################################################
Login gennem en OpenID-udbyder
#################################################################

.. topic:: Overview

    :Date: |today|

.. contents::
    :depth: 3

GC2 kan lade brugerne logge ind gennem en ekstern OpenID Connect-udbyder,
f.eks. Keycloak. Der er to veje ind:

* **Login på GC2's login-side.** GC2's egen login-side viser en knap
  "Continue with <udbyder>". GC2 sender browseren til udbyderen, modtager
  svaret, finder eller opretter brugeren og fortsætter det almindelige
  code- eller device-flow. Klienter som Vidi, GC2 App og gc2-cli skal ikke
  ændres: de får almindelige GC2-tokens.
* **Token exchange.** En klient, der allerede har et token fra udbyderen
  (f.eks. en portal med single sign-on), kan bytte det til GC2-tokens på
  ``POST /api/v4/oauth``.

v4-API'et tager aldrig selv imod udbyderens tokens. Alle kald bruger GC2's
eget token, som er udstedt for én database.

Opsætning
=================================================================

Opsætningen ligger i blokken ``openIdConfig`` i ``app/conf/App.php``. Der er
en udkommenteret skabelon i ``docker/conf/gc2/App.php``.

.. code-block:: php

    "openIdConfig" => [
        "clientId" => "gc2",
        "clientSecret" => "<hemmelighed fra udbyderen>",
        "label" => "Demo IdP",
        "metaDataUri" => "https://idp.example.com/realms/demo/.well-known/openid-configuration",
        "scope" => "openid email profile",
        "logoutUri" => "https://idp.example.com/realms/demo/protocol/openid-connect/logout",
        "trustedClientIds" => ["my-portal"],
    ],

.. list-table::
    :header-rows: 1
    :widths: 20 80

    * - Nøgle
      - Betydning
    * - ``clientId``
      - GC2's klient-id hos udbyderen. Påkrævet.
    * - ``metaDataUri``
      - Udbyderens metadata-adresse (``.well-known/openid-configuration``).
        Påkrævet. GC2 henter udbyderens adresser, udsteder (``issuer``) og
        nøgler herfra. Metadata og nøgler gemmes i en time.
    * - ``clientSecret``
      - Hemmeligheden for den klient, GC2's login-side bruger. Kun på
        serveren; den udstilles aldrig. Når den er sat, viser login-siden
        udbyderens knap.
    * - ``brokerClientId``
      - Valgfri. En særskilt, fortrolig klient hos udbyderen til GC2's
        login-side; ``clientSecret`` er så dens hemmelighed. Uden den bruges
        ``clientId``. Brug den, når ``clientId`` skal blive ved med at være en
        offentlig klient, fordi klienter i browseren selv logger ind hos
        udbyderen med den: en fortrolig klient kan ikke bruges fra browseren.
        De to adresser nedenfor registreres på denne klient, og den skal
        udstede de samme claims som ``clientId``.
    * - ``label``
      - Teksten på knappen: "Continue with <label>". Standard ``OpenID``.
    * - ``scope``
      - Det scope, GC2 beder om. Standard ``openid email profile``.
    * - ``logoutUri``
      - Udbyderens logout-adresse. Bruges ved log ud, når udbyderens metadata
        ikke har et ``end_session_endpoint``.
    * - ``trustedClientIds``
      - Valgfri liste over andre klienter hos udbyderen, hvis tokens må byttes
        med token exchange. Uden den godtages kun tokens til ``clientId`` og
        ``brokerClientId``.
    * - ``authUri``, ``tokenUri``, ``host``, ``redirectUris``
      - Bruges af klienter, der selv logger ind hos udbyderen. De udstilles
        sammen med ``clientId``, ``metaDataUri``, ``scope`` og ``logoutUri`` i
        ``open_id`` på ``GET /api/v4/options``. GC2's egen login bruger dem
        ikke.

Uden ``clientId`` og ``metaDataUri`` er login gennem udbyderen slået fra.

Hos udbyderen
-----------------------------------------------------------------

GC2 er en fortrolig klient (confidential client) hos udbyderen og bruger
authorization code-flowet med PKCE (``S256``). Registrér to adresser på
klienten, hvor ``<host>`` er GC2's ``host`` i ``App.php`` (f.eks.
``https://gc2.example.com``):

* Redirect URI: ``<host>/openid/callback``
* Post logout redirect URI: ``<host>/signout/done``

.. warning::
    GC2 finder en eksisterende underbruger ud fra brugernavnet og e-mailen i
    udbyderens token (se :ref:`openid_claims`). GC2 kontrollerer ikke
    ``email_verified``. Udbyderen skal derfor have styr på brugernavne og
    e-mails: brugerne må ikke frit kunne oprette sig selv, og de må ikke selv
    kunne ændre deres brugernavn eller e-mail. Ellers kan en bruger hos
    udbyderen blive koblet til en eksisterende underbruger i GC2 med samme
    navn eller e-mail.

Login-siden
-----------------------------------------------------------------

Når ``clientSecret`` er sat, viser GC2's login-side knappen "Continue with
<label>" **i stedet for** formularen med brugernavn og adgangskode og i stedet
for knapperne til Google, GitHub og GitLab. GC2's engangskode på e-mail hører
til adgangskodeformularen og bruges derfor ikke på sådan en server; en anden
faktor er udbyderens sag.

``password``-granten på ``POST /api/v4/oauth`` virker fortsat, også på en
server med udbyderens knap.

En server med ``openIdConfig`` uden ``clientSecret`` (sat op til v2-login)
beholder adgangskodeformularen.

.. _openid_claims:

Claims
=================================================================

GC2 læser disse claims i udbyderens token:

.. list-table::
    :header-rows: 1
    :widths: 22 78

    * - Claim
      - Brug
    * - ``database``
      - De databaser, brugeren må logge ind i: en kommasepareret liste eller
        ``*`` for alle. Påkrævet.
    * - ``superuser``
      - De databaser, hvor brugeren må logge ind **som databasens ejer**: en
        kommasepareret liste eller ``*``. Databasen skal også være tilladt af
        ``database``. Uden dette claim kan man aldrig logge ind som ejer.
    * - ``preferred_username``
      - Underbrugerens navn. Påkrævet.
    * - ``email``
      - Underbrugerens e-mail. Påkrævet, når underbrugeren oprettes.
    * - ``gc2_properties``
      - Et JSON-objekt, som gemmes i brugerens ``properties`` ved hvert login
        og kommer med i GC2's token. Mangler claimet, eller er det ikke et
        objekt, bliver brugerens ``properties`` ikke ændret.

**Database og rolle.** Når klienten har angivet en database (``parentdb``),
logges der ind i den som underbruger. Ellers: tillader claims præcis ét valg,
bruges det; er der flere, viser GC2 en side, hvor brugeren vælger database og
rolle. Med ``database: "*"`` skriver brugeren selv databasens navn. En database,
som ``superuser`` dækker, tilbydes både som underbruger og "as owner".
Valgsiden bærer et engangs-token, som GC2 kræver tilbage sammen med valget; et
valg uden det rigtige token afvises, og login-forsøget opgives. Når brugeren er
logget ind, får browserens session et nyt id.

**Underbrugeren.** Et ejer-login bruger databasens ejerkonto. Ellers finder
GC2 underbrugeren i databasen sådan, som v2-login gør:

#. Ligner ``preferred_username`` en e-mail, søges der på e-mailen hos
   databasens underbrugere.
#. Ellers, eller når der ikke er noget fund, søges der på brugernavnet.

Findes underbrugeren ikke, oprettes den med ``preferred_username`` som navn,
``email`` som e-mail og en tilfældig adgangskode.

Rettigheder fra claims: claim_acl.json
=================================================================

En underbrugers rettigheder til lag og dens brugergrupper kan styres fra
udbyderens claims med filen ``app/conf/claim_acl.json``. Filen har en blok
pr. database. Hver nøgle har formen ``<claim>-><værdi>`` og matcher, når
claimet har værdien (for et array: indeholder den; ``*`` matcher alle
værdier).

.. code-block:: json

    {
        "mydb": {
            "groups->gis-editors": {
                "__write": ["public.roads"],
                "__read": ["public.parcels"],
                "__membership": ["editors"]
            },
            "groups->gis-viewers": {
                "__read": ["public.roads", "public.parcels"]
            }
        }
    }

* ``__read`` og ``__write`` er relationer (``schema.tabel``). Skrive giver
  også læse. Ved login tildeles kun fulde navne; ``*`` og ``schema.*`` springes
  over.
* ``__membership`` er de brugergrupper, underbrugeren skal være medlem af.
* ``__default`` gælder, når ingen anden nøgle matcher.
* ``__rules`` (geofence) bruges ikke af dette login.

Filen bruges ved **hvert** login af en underbruger, både på login-siden og
ved token exchange:

* **Et match erstatter rettigheder, der er sat i hånden i GC2.** Matcher en
  nøgle, sættes alle underbrugerens rettigheder til lag til ``none``, og
  derefter sættes de matchede relationer til ``read`` eller ``write``.
  Brugergrupperne erstattes af de matchende nøglers ``__membership``; en
  matchende nøgle uden ``__membership`` fjerner grupperne.
* **Intet match lader underbrugeren være.** Har databasen ingen blok, eller
  matcher ingen nøgle (og er der ingen ``__default``), ændres der intet. Sådan en underbrugers rettigheder kan
  stadig sættes i GC2.

Ejerkontoen berøres aldrig af ``claim_acl.json``.

Token exchange
=================================================================

En klient, der har et ID- eller access-token (JWT) fra udbyderen, kan bytte
det til GC2-tokens (RFC 8693). Der startes ingen session.

.. code-block:: http

    POST /api/v4/oauth HTTP/1.1
    Content-Type: application/json

    {
        "grant_type": "urn:ietf:params:oauth:grant-type:token-exchange",
        "subject_token": "eyJhbGciOiJSUzI1NiIsImtpZCI6...",
        "subject_token_type": "urn:ietf:params:oauth:token-type:id_token",
        "client_id": "gc2-cli",
        "database": "mydb",
        "superuser": false
    }

* ``subject_token_type`` er ``urn:ietf:params:oauth:token-type:id_token``
  eller ``urn:ietf:params:oauth:token-type:access_token``. Begge valideres
  ens: signatur, ``exp`` (påkrævet), ``iss`` mod udbyderens ``issuer``, og at
  tokenet er udstedt til ``clientId``, ``brokerClientId`` eller en af
  ``trustedClientIds``. Har
  tokenet et ``azp``, skal det være en af disse klienter; kun når ``azp``
  mangler, bruges ``aud`` (en streng eller en liste).
* Tokenets header skal have et ``kid``, som findes blandt udbyderens nøgler
  (``jwks_uri``). Algoritmen kommer fra nøglen (``RS256``, når nøglen ikke
  angiver en).
* GC2 tåler op til 60 sekunders forskel mellem udbyderens og sit eget ur på
  ``exp``, ``nbf`` og ``iat``. Det gælder også ID-tokenet på login-siden.
* ``client_id`` er en GC2-klient i databasen. En fortrolig klient sender også
  ``client_secret``.
* ``database`` kan udelades, når ``database``-claimet nævner præcis én
  database.
* ``superuser`` (standard ``false``) logger ind som databasens ejer og
  kræver, at ``superuser``-claimet dækker databasen.

Svaret er det almindelige token-svar med ``issued_token_type`` i tillæg:

.. code-block:: http

    HTTP/1.1 201 Created
    Content-Type: application/json

    {
        "access_token": "eyJ0eXAiOiJKV1QiLCJhbGciOi...",
        "token_type": "bearer",
        "expires_in": 3600,
        "refresh_token": "eyJ0eXAiOiJKV1QiLCJhbGciOi...",
        "scope": "",
        "issued_token_type": "urn:ietf:params:oauth:token-type:access_token"
    }

Access-tokenet fornyes med ``refresh_token``-granten som ellers.

Et JSON-legeme kontrolleres først mod forespørgslens skema; mangler et
påkrævet felt (``client_id``, ``subject_token``, ``subject_token_type``), eller
har et felt en ukendt værdi, svarer GC2 400 med sin almindelige fejlform.
Derefter har fejl formen ``{"error": "...", "error_description": "..."}``:

.. list-table::
    :header-rows: 1
    :widths: 12 28 60

    * - Status
      - ``error``
      - Hvornår
    * - 400
      - ``invalid_request``
      - ``database`` mangler, og claimet nævner ikke præcis én database, eller
        ``database`` er ikke et gyldigt databasenavn (kun bogstaver, tal,
        ``_`` og ``-``).
    * - 400
      - ``invalid_grant``
      - Tokenet kan ikke valideres, eller claims tillader ikke databasen eller
        ejer-rollen, eller brugeren kan ikke findes eller oprettes.
    * - 400
      - ``unsupported_grant_type``
      - Serveren har ingen udbyder sat op.
    * - 401
      - ``invalid_client``
      - Klienten findes ikke i databasen, eller hemmeligheden mangler eller er
        forkert.
    * - 500
      - ``server_error``
      - Brugeren kunne ikke slås op, eller egenskaber og rettigheder kunne ikke
        gemmes, af en uventet årsag. Detaljen står i serverens log. Kan brugeren
        ikke oprettes, er svaret 400 ``invalid_grant``.
    * - 502
      - ``temporarily_unavailable``
      - Udbyderens metadata eller nøgler kan ikke hentes.

En ældre GC2-server kender ikke granten. Et JSON-legeme afvises af skemaet med
400; et form-legeme (``application/x-www-form-urlencoded``) får 401 med
``unsupported_grant_type``. En klient bør kunne falde tilbage i begge tilfælde.

Log ud
=================================================================

``/signout?redirect_uri=...`` afslutter GC2-sessionen. Var sessionen startet
gennem udbyderen, sendes browseren videre til udbyderens
``end_session_endpoint`` (fra metadata; ellers ``logoutUri``) med
``id_token_hint`` og ``post_logout_redirect_uri`` = ``<host>/signout/done``.
Udbyderen sender browseren tilbage til ``/signout/done``, som sender den
videre til ``redirect_uri``. Kan udbyderens metadata ikke hentes, logges
brugeren kun ud af GC2.

En klient, der er logget ind med token exchange, har ingen GC2-session. Den
logger selv ud hos udbyderen (``open_id.logout_uri`` fra
``GET /api/v4/options``) og smider sine GC2-tokens væk.

Levetider
=================================================================

Et GC2 access-token lever en time, et refresh-token 24 timer, og en fornyelse
giver ikke et nyt refresh-token. Ved fornyelse spørges hverken udbyderen eller
GC2's brugertabel; det nye access-token får refresh-tokenets oplysninger.

En bruger, der spærres hos udbyderen, eller hvis grupper ændres, beholder
derfor adgangen fra sit sidste login i **op til ca. 25 timer**. Ændringer slår
igennem ved næste login.
