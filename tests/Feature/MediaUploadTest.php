<?php

namespace Tests\Feature;

use App\Actions\MediaAction;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class MediaUploadTest extends TestCase
{
    /**
     * @dataProvider contentTypes
     */
    public function test_uploaded_image_keeps_its_extension(string $contentType): void
    {
        $user = new User();
        $user->id = 1;
        Sanctum::actingAs($user);

        // Nothing is written to disk or to the database
        $this->mock(MediaAction::class, function (MockInterface $mock) {
            $mock->shouldReceive('uploadMedia')->once()
                ->withArgs(fn($file, $name, $path) => preg_match('/^\d+_image\.jpg$/', $name) === 1
                    && $path === 'public/1/');
        });

        $image = UploadedFile::fake()->image('image.jpg');
        $file = new UploadedFile($image->getPathname(), 'image.jpg', $contentType, null, true);

        $response = $this->post('/api/media/upload', ['file' => $file], ['Accept' => 'application/json']);

        $response->assertOk();
        $this->assertMatchesRegularExpression('#/storage/1/\d+_image\.jpg$#', $response->json('file'));
    }

    public static function contentTypes(): array
    {
        return [
            'standard' => ['image/jpeg'],
            'non-standard' => ['image/jpg'],
            'wildcard' => ['image/*'],
            'generic' => ['application/octet-stream'],
        ];
    }
}
