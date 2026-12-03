<?php

declare(strict_types=1);

namespace app\tests\Integration\Controllers;

use app\controllers\widget;
use app\tests\Integration\IntegrationTestCase;
use gcgov\framework\models\controllerDataResponse;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The pattern for the integration tier: seed real documents with ::save(), call the
 * controller directly, and assert on the controllerDataResponse it returns - against a
 * real MongoDB replica set. Skips when APP_TEST_MONGO_URI is unset (see IntegrationTestCase).
 */
#[CoversClass(widget::class)]
final class WidgetTest extends IntegrationTestCase {

	private function seed( string $name ): \app\models\widget {
		$model       = new \app\models\widget();
		$model->name = $name;
		\app\models\widget::save( $model );

		return $model;
	}


	public function testGetAllReturnsTheSeededWidgets(): void {
		$this->seed( 'First' );
		$this->seed( 'Second' );

		$response = ( new widget() )->getAll();

		$this->assertInstanceOf( controllerDataResponse::class, $response );
		$names = array_map( static fn( \app\models\widget $w ) => $w->name, $response->getData() );
		sort( $names );
		$this->assertSame( [ 'First', 'Second' ], $names );
	}


	public function testGetOneWithNewReturnsAnUnsavedWidget(): void {
		$widget = ( new widget() )->getOne( 'new' )->getData();

		$this->assertInstanceOf( \app\models\widget::class, $widget );
		$this->assertSame( '', $widget->name );
	}


	public function testGetOneReturnsTheSeededWidget(): void {
		$seeded = $this->seed( 'Seeded' );

		$widget = ( new widget() )->getOne( (string)$seeded->_id )->getData();

		$this->assertSame( 'Seeded', $widget->name );
	}


	public function testDeleteRemovesTheWidget(): void {
		$seeded = $this->seed( 'Doomed' );

		$response = ( new widget() )->delete( (string)$seeded->_id );

		$this->assertSame( 204, $response->getHttpStatus() );
		$this->assertSame( [], ( new widget() )->getAll()->getData() );
	}

}
