<?php

namespace Folklore\Tests\Feature\Panneau;

use Folklore\Contracts\Repositories\Pages;
use Folklore\Entities\Image as ImageEntity;
use Folklore\Tests\Feature\Panneau\Fixtures\MediaValues\ImagePage;
use Folklore\Tests\Feature\Panneau\Fixtures\MediaValues\MediaValuesServiceProvider;
use Illuminate\Support\Facades\DB;
use Panneau\Contracts\MediaValueReader;
use Panneau\Media\MediaValue;

/**
 * The image fields of a site's resources give the editor the transform saved for this use, as
 * the media of blocks do, with no site code: the plugin's `MediaValueReader` reads the `Image`
 * entities and the values of the cast (`{ "id": <media>, "transform" }`) that a `toItem()` or a
 * `resolveUsing()` gives. On the plugin's `Pages`, and on a resource with its own `toItem()`.
 */
class ResourceMediaValuesTest extends StandardResourcesTestCase
{
    private const PATH = '/panneau/api/resources/image-pages';

    private const RAW_PATH = '/panneau/api/resources/raw-image-pages';

    private const TRANSFORM = ['crop' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1], 'rotate' => 90, 'focalPoint' => ['x' => 0.5, 'y' => 0.25]];

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), MediaValuesServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('site.pages.model', ImagePage::class);
    }

    /**
     * The page's data as stored, without the cast.
     *
     * @return array<string, mixed>
     */
    private function storedData(string $id): array
    {
        return json_decode((string) DB::table('pages')->where('id', $id)->value('data'), true);
    }

    public function test_the_image_fields_of_pages_give_their_transform_back()
    {
        $image = $this->image('Portrait');
        $other = $this->image('Landscape');

        $created = $this->postJson(self::PATH, [
            'title' => ['fr' => 'Page', 'en' => 'Page'],
            'image' => ['id' => $image->uid, 'transform' => self::TRANSFORM],
            'poster' => ['fr' => ['id' => $other->uid, 'transform' => self::TRANSFORM], 'en' => ['id' => $other->uid]],
            'gallery' => [['id' => $other->uid, 'transform' => self::TRANSFORM], ['id' => $image->uid]],
        ])->assertCreated();
        $id = $created->json('data.id');

        // The data keeps the transform beside the reference; an image without one stays a reference
        $stored = $this->storedData($id);
        $this->assertEquals(['id' => 'medias://'.$image->id, 'transform' => self::TRANSFORM], $stored['image']);
        $this->assertEquals('medias://'.$other->id, $stored['poster']['en']);
        $this->assertEquals([['id' => 'medias://'.$other->id, 'transform' => self::TRANSFORM], 'medias://'.$image->id], $stored['gallery']);

        foreach ([$created, $this->getJson(self::PATH.'/'.$id)->assertOk()] as $response) {
            $response
                ->assertJsonPath('data.image.id', $image->uid)
                ->assertJsonPath('data.image.resource', 'medias')
                ->assertJsonPath('data.image.label', 'Portrait')
                ->assertJsonPath('data.image.transform', self::TRANSFORM)
                ->assertJsonPath('data.poster.fr.id', $other->uid)
                ->assertJsonPath('data.poster.fr.transform', self::TRANSFORM)
                ->assertJsonPath('data.poster.en.id', $other->uid)
                ->assertJsonMissingPath('data.poster.en.transform')
                ->assertJsonPath('data.gallery.0.id', $other->uid)
                ->assertJsonPath('data.gallery.0.transform', self::TRANSFORM)
                ->assertJsonPath('data.gallery.1.id', $image->uid)
                ->assertJsonPath('data.gallery.1.label', 'Portrait')
                ->assertJsonMissingPath('data.gallery.1.transform');
        }

        // Saving what the admin got back keeps the transforms
        $item = $this->getJson(self::PATH.'/'.$id)->json('data');
        $this->patchJson(self::PATH.'/'.$id, [
            'title' => ['fr' => 'Page, modifiée', 'en' => 'Page'],
            'image' => $item['image'],
            'poster' => $item['poster'],
            'gallery' => $item['gallery'],
        ])->assertOk()->assertJsonPath('data.image.transform', self::TRANSFORM);
        $this->assertEquals($stored['image'], $this->storedData($id)['image']);
        $this->assertEquals($stored['poster'], $this->storedData($id)['poster']);
        $this->assertEquals($stored['gallery'], $this->storedData($id)['gallery']);

        // Saving without the transform removes it
        $this->patchJson(self::PATH.'/'.$id, ['image' => ['id' => $image->uid]])
            ->assertOk()
            ->assertJsonPath('data.image.id', $image->uid)
            ->assertJsonMissingPath('data.image.transform');
        $this->assertSame('medias://'.$image->id, $this->storedData($id)['image']);
    }

    public function test_an_image_without_a_transform_is_unchanged()
    {
        $image = $this->image('Portrait');
        $id = $this->app->make(Pages::class)->create(['title' => ['fr' => 'Page'], 'image' => ['id' => $image->uid]])->id();

        $this->getJson(self::PATH.'/'.$id)->assertOk()
            ->assertJsonPath('data.image.id', $image->uid)
            ->assertJsonPath('data.image.resource', 'medias')
            ->assertJsonPath('data.image.label', 'Portrait')
            ->assertJsonMissingPath('data.image.transform');
        $this->assertSame('medias://'.$image->id, $this->storedData($id)['image']);
    }

    public function test_a_resource_with_its_own_to_item_gives_the_values_of_the_cast_back()
    {
        $image = $this->image('Portrait');
        $other = $this->image('Landscape');
        $id = $this->app->make(Pages::class)->create([
            'title' => ['fr' => 'Page'],
            'image' => ['id' => $image->uid, 'transform' => self::TRANSFORM],
            'poster' => ['fr' => ['id' => $other->uid, 'transform' => self::TRANSFORM], 'en' => ['id' => $other->uid]],
            'gallery' => [['id' => $other->uid, 'transform' => self::TRANSFORM], ['id' => $image->uid]],
        ])->id();

        $this->getJson(self::RAW_PATH.'/'.$id)->assertOk()
            ->assertJsonPath('data.image.id', $image->uid)
            ->assertJsonPath('data.image.resource', 'medias')
            ->assertJsonPath('data.image.label', 'Portrait')
            ->assertJsonPath('data.image.transform', self::TRANSFORM)
            ->assertJsonPath('data.poster.fr.transform', self::TRANSFORM)
            ->assertJsonPath('data.poster.en.id', $other->uid)
            ->assertJsonMissingPath('data.poster.en.transform')
            ->assertJsonPath('data.gallery.0.transform', self::TRANSFORM)
            ->assertJsonPath('data.gallery.1.id', $image->uid)
            ->assertJsonMissingPath('data.gallery.1.transform')
            // In a group too
            ->assertJsonPath('data.share.image.id', $image->uid)
            ->assertJsonPath('data.share.image.transform', self::TRANSFORM)
            // A field that keeps no transforms gets none
            ->assertJsonPath('data.fixed.id', $image->uid)
            ->assertJsonPath('data.fixed.label', 'Portrait')
            ->assertJsonMissingPath('data.fixed.transform');
    }

    public function test_a_resource_with_its_own_to_item_gives_image_entities_back()
    {
        $image = $this->image('Portrait');
        $other = $this->image('Landscape');
        $id = $this->app->make(Pages::class)->create([
            'title' => ['fr' => 'Page'],
            'image' => ['id' => $image->uid, 'transform' => self::TRANSFORM],
            'gallery' => [['id' => $other->uid, 'transform' => self::TRANSFORM], ['id' => $image->uid]],
        ])->id();

        $this->getJson(self::RAW_PATH.'/'.$id)->assertOk()
            ->assertJsonPath('data.entity.id', $image->uid)
            ->assertJsonPath('data.entity.resource', 'medias')
            ->assertJsonPath('data.entity.label', 'Portrait')
            ->assertJsonPath('data.entity.transform', self::TRANSFORM)
            ->assertJsonPath('data.entities.0.id', $other->uid)
            ->assertJsonPath('data.entities.0.transform', self::TRANSFORM)
            ->assertJsonPath('data.entities.1.id', $image->uid)
            ->assertJsonPath('data.entities.1.label', 'Portrait')
            ->assertJsonMissingPath('data.entities.1.transform');
    }

    public function test_no_transform_reaches_the_admin_when_it_keeps_none()
    {
        // The legacy mode of image URLs turns transforms off (docs/decisions/0029)
        config(['panneau.media.transforms' => false]);
        $image = $this->image('Portrait');
        $id = $this->app->make(Pages::class)->create([
            'title' => ['fr' => 'Page'],
            'image' => ['id' => $image->uid, 'transform' => self::TRANSFORM],
        ])->id();

        foreach ([self::PATH, self::RAW_PATH] as $path) {
            $this->getJson($path.'/'.$id)->assertOk()
                ->assertJsonPath('data.image.id', $image->uid)
                ->assertJsonPath('data.image.label', 'Portrait')
                ->assertJsonMissingPath('data.image.transform');
        }
        $this->getJson(self::RAW_PATH.'/'.$id)->assertOk()
            ->assertJsonPath('data.entity.id', $image->uid)
            ->assertJsonMissingPath('data.entity.transform');
    }

    public function test_the_reader_reads_folklore_entities()
    {
        $image = $this->image('Portrait');
        $entity = ImageEntity::fromValue($image);
        $this->assertInstanceOf(ImageEntity::class, $entity);
        $reader = $this->app->make(MediaValueReader::class);

        // An image with its transform, alone or as the value of the cast
        $this->assertEquals(new MediaValue($image, self::TRANSFORM), $reader->read($entity->withTransform(self::TRANSFORM)));
        $this->assertEquals(new MediaValue($image, self::TRANSFORM), $reader->read(['id' => $entity, 'transform' => self::TRANSFORM]));
        $this->assertEquals(new MediaValue($image, self::TRANSFORM, 'medias'), $reader->read(['id' => $entity, 'transform' => self::TRANSFORM, 'resource' => 'medias']));
        $this->assertEquals(new MediaValue($image, self::TRANSFORM), $reader->read(['id' => $image, 'transform' => self::TRANSFORM]));
        // Without a transform: the model
        $this->assertEquals(new MediaValue($image), $reader->read($entity));
        $this->assertEquals(new MediaValue($image), $reader->read(['id' => $entity]));
        $this->assertEquals(new MediaValue($image), $reader->read($image));
        // A media that is gone, and what the field reads itself
        $this->assertEquals(new MediaValue(null), $reader->read(['id' => null]));
        $this->assertNull($reader->read($image->uid));
        $this->assertNull($reader->read(['id' => $image->uid, 'transform' => self::TRANSFORM]));
    }
}
