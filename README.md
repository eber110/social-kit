# SocialKit (`eber110/social-kit`)

[![CI](https://github.com/eber110/social-kit/actions/workflows/ci.yml/badge.svg)](https://github.com/eber110/social-kit/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/eber110/social-kit.svg?style=flat-square)](https://packagist.org/packages/eber110/social-kit)
[![PHP Version](https://img.shields.io/packagist/php-v/eber110/social-kit.svg?style=flat-square)](https://packagist.org/packages/eber110/social-kit)
[![License](https://img.shields.io/github/license/eber110/social-kit.svg?style=flat-square)](LICENSE)

Librería PHP 8.1+ **agnóstica de framework** y 100% compatible con estándares **PSR (PHP-FIG)** para integrar más de **20 redes sociales, feeds RSS/Atom y oEmbed oficiales** mediante una única API limpia, segura y predecible.

Diseñada para cubrir dos enfoques desde un mismo núcleo:
1. **Enfoque público (tiendas, marketplaces y portfolios):** mostrar perfiles, seguidores, feeds normalizados, tarjetas oEmbed oficiales y muros combinados con caché *stale-on-error* y sin depender de App Reviews en redes abiertas.
2. **Enfoque personal y de equipo (publicación y automatización):** conectar cuentas propias mediante OAuth 2.0 + PKCE o tokens cifrados para validar, programar (`PublishPlanner`) y publicar contenido desde aplicaciones PHP, CLI o agentes de IA.

## Estándares PSR soportados

`eber110/social-kit` no impone ningún cliente HTTP, caché ni framework concreto. Inyecta las implementaciones de tu proyecto (Eber Framework, Symfony, Laravel, Slim o PHP puro):

| Estándar | Interfaz | Uso en SocialKit |
|---|---|---|
| **PSR-4** | Autoloading | Namespace `Eber110\SocialKit\` |
| **PSR-18** | `Psr\Http\Client\ClientInterface` | Transporte HTTP seguro (protección SSRF y mocks offline) |
| **PSR-17 / PSR-7** | `RequestFactoryInterface`, `StreamFactoryInterface`, `MessageInterface` | Construcción de peticiones y respuestas HTTP |
| **PSR-16** | `Psr\SimpleCache\CacheInterface` | Caché de perfiles, feeds y oEmbed con respaldo *stale-on-error* |
| **PSR-3** | `Psr\Log\LoggerInterface` | Registro estructurado sin exponer tokens ni secretos |
| **PSR-20** | `Psr\Clock\ClockInterface` | Control determinista de expiración de tokens y programación |

## Matriz completa de proveedores (`v1.1.0`)

### Enfoque Público sin App Review
| Proveedor | Clase | Perfil / Feed | Publicación | Notas clave |
|---|---|---|---|---|
| **Bluesky** | `BlueskyProvider` | Público sin auth | Sí (`createRecord`, `uploadBlob`, facets UTF-8) | AT Protocol; App Password + `refreshSession` |
| **Mastodon** | `MastodonProvider` | Público federado | Sí (`statuses`, `scheduled_at`, `Idempotency-Key`) | Registro dinámico `/api/v1/apps` + protección SSRF |
| **YouTube** | `YouTubeProvider` | RSS gratis + API Key | Sí (Resumable Upload `videos.insert` Videos/Shorts) | OAuth 2.0 + programación nativa (`publishAt`) |
| **RSS / Atom** | `RssFeedProvider` | RSS 2.0 / Atom 1.0 | — | Medium, Substack, WordPress, Dev.to, Hashnode (anti-XXE) |
| **oEmbed** | `OEmbedProvider` | Tarjeta HTML oficial | — | YouTube, TikTok, X, Bluesky, Vimeo, Instagram (con Meta Token) |
| **GitHub** | `GitHubProvider` | Público / Bearer | — | Perfiles y repositorios recientes |
| **Twitch** | `TwitchProvider` | Helix API | — | Perfiles, seguidores, VODs y `requestAppAccessToken()` |

### Redes Principales, OAuth 2.0, Publicación y Comunidades
| Proveedor | Clase | Perfil / Feed | Publicación | Notas clave |
|---|---|---|---|---|
| **Instagram** | `InstagramProvider` | OAuth (Unified Login `graph.facebook.com` + `config_id` / SUAT o Instagram Login legado) | Sí (2 pasos Container → Poll → Publish; Reels/Carrusel/Stories) | Business/Creator sin exigir Facebook Page |
| **Threads** | `ThreadsProvider` | OAuth + Insights | Sí (texto ≤500 chars, imagen, video, carrusel en 2 pasos) | Token long-lived 60d automático |
| **Facebook Pages** | `FacebookPageProvider` | OAuth (`listManagedPages`) | Sí (Pages only: feed, foto, video, programación nativa) | Rechaza perfiles personales y Facebook Groups |
| **LinkedIn** | `LinkedInProvider` | OIDC + Org Posts | Sí (`/rest/posts` self-serve `w_member_social`) | Feed personal cerrado por política de LinkedIn |
| **Telegram** | `TelegramProvider` | `getChat` + miembros | Sí (`sendMessage`, `sendPhoto`, `sendVideo`, `sendMediaGroup`) | Bot API oficial sin App Review |
| **Discord** | `DiscordProvider` | Guilds (Bot API v10) | Sí (Webhooks con embeds ricos y Bot channels) | Sin fricción para comunidades y avisos |

### Redes Comerciales Extendidas, Portfolios y Agregador Opcional
| Proveedor | Clase | Perfil / Feed | Publicación | Notas clave |
|---|---|---|---|---|
| **Pinterest** | `PinterestProvider` | API v5 (`listBoards`) | Sí (`POST /v5/pins` con `boardId` e imagen) | Soporta modo Sandbox (Trial) y Producción |
| **TikTok** | `TikTokProvider` | Display API v2 | Sí (`inbox_draft` sin auditoría o `direct_post`) | Consulta `creator_info/query` + `checkPublishStatus()` |
| **X (Twitter)** | `XProvider` | API v2 OAuth PKCE | Sí (`POST /2/tweets`) | `CostGuard` obligatorio y guardia contra *link tax* (\$0.200) |
| **Tumblr** | `TumblrProvider` | API Key / OAuth 2.0 | Sí (NPF: texto, imágenes, enlaces y cola) | Ideal para artistas e ilustradores |
| **Reddit** | `RedditProvider` | OAuth (`r/sub`, `u/user`) | Sí (`POST /api/submit` texto o enlace) | User-Agent obligatorio (uso gratuito no comercial) |
| **Dribbble** | `DribbbleProvider` | API v2 OAuth | — | Portfolios de diseño gráfico y UI/UX |
| **Vimeo** | `VimeoProvider` | API v3.4 OAuth / Token | — | Portfolios audiovisuales con duración y reproducciones |
| **Postiz (Puente)** | `PostizAggregatorProvider` | `listIntegrations` + posts | Sí (multired inmediata o programada) | Compatible con Postiz Cloud o self-hosted (anti-SSRF) |

## Instalación

```bash
composer require eber110/social-kit:^1.0
```

## Uso rápido — Enfoque Público (Perfiles, Feeds, oEmbed y Muro Combinado)

```php
<?php

declare(strict_types=1);

use Eber110\SocialKit\Providers\BlueskyProvider;
use Eber110\SocialKit\Providers\GitHubProvider;
use Eber110\SocialKit\Providers\MastodonProvider;
use Eber110\SocialKit\Providers\OEmbedProvider;
use Eber110\SocialKit\Providers\RssFeedProvider;
use Eber110\SocialKit\Providers\YouTubeProvider;
use Eber110\SocialKit\SocialClient;

$social = new SocialClient(
  httpClient: $psr18Client,
  requestFactory: $psr17RequestFactory,
  streamFactory: $psr17StreamFactory,
  cache: $psr16Cache,   // opcional (habilita caché stale-on-error)
  logger: $psr3Logger,  // opcional
  clock: $psr20Clock,   // opcional
);

$transport = $social->transport();

$social
  ->registerProvider(new BlueskyProvider($transport))
  ->registerProvider(new MastodonProvider($transport))
  ->registerProvider(new YouTubeProvider($transport, apiKey: $_ENV["YOUTUBE_API_KEY"] ?? null))
  ->registerProvider(new RssFeedProvider($transport))
  ->registerProvider(new GitHubProvider($transport))
  ->registerOEmbedResolver(new OEmbedProvider($transport));

$perfil = $social->profile("bluesky", "eber.bsky.social", ttl: 3600);
$videos = $social->feed("youtube", "UC_x5XG1OV2P6uZZ5FSM9Ttw", limit: 6);
$embed  = $social->oembed("https://youtu.be/dQw4w9WgXcQ", ttl: 86400);

$muro = $social->aggregateFeed([
  ["network" => "bluesky", "handle" => "eber.bsky.social", "limit" => 4],
  ["network" => "youtube", "target" => "UC_x5XG1OV2P6uZZ5FSM9Ttw", "limit" => 4],
  ["network" => "rss", "url" => "https://blog.ejemplo.com/feed.xml", "limit" => 4],
], limit: 12);
```

## Uso rápido — Enfoque Personal/Equipo (OAuth, Publicación, CostGuard y Planificador)

```php
<?php

declare(strict_types=1);

use DateTimeImmutable;
use Eber110\SocialKit\Dto\PublishPayload;
use Eber110\SocialKit\Dto\SocialMediaItem;
use Eber110\SocialKit\Providers\InstagramProvider;
use Eber110\SocialKit\Providers\ThreadsProvider;
use Eber110\SocialKit\Providers\XProvider;
use Eber110\SocialKit\Security\CostGuard;

$costGuard = new CostGuard(["x" => 5.00]); // Límite máximo de $5 USD para X Pay-Per-Use

$social
  ->registerProvider(new InstagramProvider($transport, appId: $_ENV["IG_APP_ID"], appSecret: $_ENV["IG_APP_SECRET"]))
  ->registerProvider(new ThreadsProvider($transport, appId: $_ENV["TH_APP_ID"], appSecret: $_ENV["TH_APP_SECRET"]))
  ->registerProvider(new XProvider($transport, costGuard: $costGuard, clientId: $_ENV["X_CLIENT_ID"]));

// 1. Flujo OAuth 2.0 con state anti-CSRF y PKCE S256
$auth = $social->authUrl("threads", redirectUri: "https://miapp.cl/social/callback");
// ... tras recibir el callback:
$token = $social->connectCallback(
  network: "threads",
  accountId: "team-threads",
  code: $_GET["code"],
  redirectUri: "https://miapp.cl/social/callback",
  codeVerifier: $auth["codeVerifier"],
  expectedState: $auth["state"],
  receivedState: $_GET["state"],
);

// 2. Publicación directa con validación previa y auto-refresh de token
$payload = new PublishPayload(
  text: "Lanzamos SocialKit v1.0.0 con más de 20 integraciones PSR!",
  media: [SocialMediaItem::image("https://miapp.cl/lanzamiento.jpg", altText: "Portada")],
);

$resultado = $social->publish("threads", "team-threads", $payload);

// 3. Planificador (cola programada, backoff exponencial y polling asíncrono)
$planner = $social->planner(maxAttempts: 3, baseBackoffSeconds: 60);
$job = $planner->schedule("instagram", "team-ig", $payload, new DateTimeImmutable("+2 hours"));

// Desde un cron o worker:
$resumen = $planner->processDue();
$estado  = $planner->pollPending($job->id);
```

## Seguridad integrada por defecto

- **Protección anti-SSRF (`DefaultUrlGuard`):** todas las URLs externas y dominios federados (Mastodon, RSS, PDS de Bluesky, Postiz self-hosted) son validados contra esquemas no HTTPS, hosts locales (`.local`, `.internal`, `localhost`) e IPs privadas/reservadas (IPv4/IPv6).
- **Protección anti-XXE (`SafeXmlParser`):** todos los feeds RSS/Atom y YouTube Atom rechazan `<!DOCTYPE` / `<!ENTITY`, deshabilitan red en `libxml` (`LIBXML_NONET`) y aplican límite de tamaño de documento.
- **Control de presupuesto (`CostGuard`):** limita el gasto acumulado en APIs Pay-Per-Use (X API v2) y bloquea por defecto el recargo de enlaces (*link tax*) salvo confirmación explícita.
- **Redacción automática de secretos:** `SocialToken::__debugInfo()` oculta `accessToken` y `refreshToken` como `[REDACTED]`, y `TokenCipherInterface` permite cifrado autenticado en reposo.

## Pruebas locales

```bash
composer check
```

## Licencia

Distribuido bajo licencia [MIT](LICENSE).
