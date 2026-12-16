<?php

declare(strict_types=1);

namespace SSOJet\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use SSOJet\Laravel\SSOJetAuth;

/**
 * @method static bool check()
 * @method static array<string, mixed>|null user()
 * @method static \SSOJet\Oidc\TokenSet|null tokens()
 * @method static string|null accessToken()
 * @method static \SSOJet\SSOJetClient client()
 * @method static \SSOJet\Management\ManagementClient management()
 *
 * @see SSOJetAuth
 */
final class SSOJet extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return SSOJetAuth::class;
    }
}
