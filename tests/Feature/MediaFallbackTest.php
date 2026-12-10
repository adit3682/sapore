<?php

namespace Tests\Feature;

use App\Models\Menu;
use Database\Seeders\SampleMenuSeeder;
use Database\Seeders\SampleRecipeSeeder;
use Database\Seeders\SaporeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Foto menu harus terbuka walau `storage:link` belum ada. */
class MediaFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_serves_menu_and_package_photos_without_symlink(): void
    {
        Storage::disk('public')->put('menu-images/a1.jpg', 'isi-foto');
        Storage::disk('public')->put('package-images/p1.png', 'isi-paket');

        $this->get('/storage/menu-images/a1.jpg')->assertOk()->assertHeader('Cache-Control', 'max-age=86400, public');
        $this->get('/storage/package-images/p1.png')->assertOk();
    }

    public function test_missing_file_and_other_folders_are_not_served(): void
    {
        Storage::disk('public')->put('private/rahasia.txt', 'jangan');
        Storage::disk('public')->put('menu-images/.tersembunyi', 'jangan');

        $this->get('/storage/menu-images/tidak-ada.jpg')->assertNotFound();
        $this->get('/storage/private/rahasia.txt')->assertNotFound();
        $this->get('/storage/menu-images/.tersembunyi')->assertNotFound();
    }

    public function test_path_traversal_is_rejected(): void
    {
        Storage::disk('public')->put('menu-images/a1.jpg', 'isi-foto');

        $this->get('/storage/menu-images/../../.env')->assertNotFound();
        $this->get('/storage/menu-images/..%2F..%2F.env')->assertNotFound();
        $this->get('/storage/menu-images/sub/a1.jpg')->assertNotFound();
    }

    public function test_photo_url_is_absolute_and_uses_the_request_host(): void
    {
        $this->seed(SaporeSeeder::class);
        $this->seed(SampleRecipeSeeder::class);
        $this->seed(SampleMenuSeeder::class);
        $menu = Menu::where('code', 'MN-042')->firstOrFail();
        $menu->update(['image_path' => 'menu-images/a1.jpg']);

        $this->assertMatchesRegularExpression('#^https?://[^/]+/storage/menu-images/a1\.jpg$#', $menu->imageUrl());
        $this->assertNull(Menu::whereKeyNot($menu->id)->first()?->imageUrl());
    }
}
