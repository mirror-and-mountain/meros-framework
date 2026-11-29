<?php

namespace MM\Meros\Tests\Unit;

use DOMDocument;
use DOMXPath;
use MM\Meros\Testing\TestCase;

final class PasswordFieldTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        $this->app['view']->addNamespace('field-test', dirname(__DIR__, 2) . '/src/resources/views/forms/fields');
    }

    /**
     * @return void
     */
    public function testPasswordInputHasAccessibleVisibilityToggle(): void {
        $document = $this->renderInput('password');
        $xpath = new DOMXPath($document);
        $input = $xpath->query('//input')->item(0);
        $button = $xpath->query('//button')->item(0);

        self::assertSame('password', $input->getAttribute('type'));
        self::assertSame('client-secret', $input->getAttribute('name'));
        self::assertSame('button', $button->getAttribute('type'));
        self::assertSame('Show password', $button->getAttribute('aria-label'));
        self::assertTrue($button->hasAttribute('x-cloak'));
        self::assertCount(1, $xpath->query('//button/svg[@aria-hidden="true"]'));
    }

    /**
     * @return void
     */
    public function testOtherInputsDoNotHaveVisibilityToggle(): void {
        $document = $this->renderInput('text');
        self::assertSame(0, $document->getElementsByTagName('button')->length);
        self::assertSame('text', $document->getElementsByTagName('input')->item(0)->getAttribute('type'));
    }

    /**
     * @param string $type
     * @return DOMDocument
     */
    private function renderInput(string $type): DOMDocument {
        $html = $this->app['view']->make('field-test::input', [
            'id' => 'client-secret',
            'name' => 'client-secret',
            'label' => 'Client Secret',
            'attributes' => ['type' => $type],
            'attributeString' => 'type="' . $type . '"',
            'classString' => '',
            'defaultValue' => 'example',
        ])->render();
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return $document;
    }
}
