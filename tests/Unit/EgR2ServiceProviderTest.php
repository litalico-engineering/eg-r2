<?php

declare(strict_types=1);

namespace Tests\Unit;

use Litalico\EgR2\Providers\EgR2ServiceProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EgR2ServiceProviderTest extends TestCase
{
    #[Test]
    public function unpublished_defaults_use_the_runtime_key_and_original_publish_tag(): void
    {
        self::assertSame('warning_skip', config('eg_r2.security.multiple_requirements_policy'));
        self::assertSame(base_path('routes/eg_r2.php'), config('eg_r2.route_path'));
        self::assertContains(config_path('eg_r2.php'), EgR2ServiceProvider::pathsToPublish(EgR2ServiceProvider::class, 'eg-r2-config'));
    }
}
