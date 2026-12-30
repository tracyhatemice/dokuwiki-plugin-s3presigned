<?php

namespace dokuwiki\plugin\s3presigned\test;

use DokuWikiTest;
use ReflectionMethod;

/**
 * Pins the one real user-facing guarantee action.php makes: a broken
 * CloudFront key must never stop a page from rendering.
 *
 * handleCookies() itself cannot be exercised here: its headers_sent() guard
 * is the very first statement, and headers_sent() is already true in this
 * process before any test method runs (the DokuWiki fork's own test
 * bootstrap emits output at load time - see the "Warning: Cannot modify
 * header information" lines printed by every run of this suite). So these
 * tests reach past that guard with reflection and exercise
 * sendCookiesForEntries() directly, which is where the dedup-and-send logic
 * actually lives.
 *
 * @group plugin_s3presigned
 * @group plugins
 */
class ActionCookiesTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['s3presigned'];

    public function setUp(): void
    {
        parent::setUp();

        $pem = '';
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($resource, $pem);

        global $conf;
        $conf['plugin']['s3presigned'] = [
            'aws_region' => 'us-east-1',
            'aws_access_key' => 'AKIAIOSFODNN7EXAMPLE',
            'aws_secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'url_expiration' => 3600,
            'cf_key_pair_id' => 'APKAIOSFODNN7EXAMPLE',
            'cf_private_key_file' => '',
            'cf_private_key_pem' => $pem,
            'cf_url_expiration' => 3600,
            'cf_cookie_domain' => '',
            'cf_cookie_path' => '/',
        ];

        global $DOKU_PLUGINS;
        unset($DOKU_PLUGINS['helper']['s3presigned']);
    }

    protected function sendCookiesForEntries(array $entries)
    {
        $action = plugin_load('action', 's3presigned', true);
        $method = new ReflectionMethod($action, 'sendCookiesForEntries');
        $method->invoke($action, $entries);
    }

    public function testBrokenKeyIsSwallowed()
    {
        global $conf;
        $conf['plugin']['s3presigned']['cf_private_key_pem'] = '';
        global $DOKU_PLUGINS;
        unset($DOKU_PLUGINS['helper']['s3presigned']);

        try {
            $this->sendCookiesForEntries([
                ['domain' => 'd111abcdef8.cloudfront.net', 'path' => 'videos/*'],
            ]);
        } catch (\Throwable $e) {
            $this->fail('a misconfigured key must not break page rendering, but threw: ' . $e->getMessage());
        }

        // no exception escaped - that is the entire assertion
        $this->addToAssertionCount(1);
    }

    public function testValidConfigCompletesOverMultipleDistinctDomains()
    {
        // headers_sent() is already true in this process, so
        // sendCloudFrontCookies() returns false without emitting anything;
        // this cannot assert how many sends happened, only that the dedup
        // loop runs to completion across several domains without error
        try {
            $this->sendCookiesForEntries([
                ['domain' => 'd111abcdef8.cloudfront.net', 'path' => 'videos/*'],
                ['domain' => 'd222abcdef8.cloudfront.net', 'path' => 'docs/*'],
                ['domain' => 'd111abcdef8.cloudfront.net', 'path' => 'videos/*'], // duplicate domain
            ]);
        } catch (\Throwable $e) {
            $this->fail('valid config must complete without error, but threw: ' . $e->getMessage());
        }

        $this->addToAssertionCount(1);
    }

    public function testRegistersActionHeadersSendInsteadOfTplActRender()
    {
        $action = plugin_load('action', 's3presigned', true);
        $registered = [];
        $controller = new class ($registered) extends \dokuwiki\Extension\EventHandler {
            private $registered;
            public function __construct(&$registered)
            {
                $this->registered = &$registered;
            }
            public function register_hook($event, $advise, $obj, $method, $param = null, $seq = 0)
            {
                $this->registered[] = [$event, $advise, $method];
            }
        };

        $action->register($controller);

        $this->assertSame([['ACTION_HEADERS_SEND', 'BEFORE', 'handleCookies']], $registered);
    }

    public function testShouldSendCookiesEnforcesActRevExistsHiddenAndAcl()
    {
        global $AUTH_ACL, $conf;
        $conf['useacl'] = 1;
        $conf['hidepages'] = ':secret:hidden$';

        saveWikiText('public:media', '{{cf://d111abcdef8.cloudfront.net/videos/*?cookies}}', 'setup');
        saveWikiText('private:media', '{{cf://d111abcdef8.cloudfront.net/videos/*?cookies}}', 'setup');
        saveWikiText('secret:hidden', '{{cf://d111abcdef8.cloudfront.net/videos/*?cookies}}', 'setup');

        $AUTH_ACL = [
            "public:*\t@ALL\t1\n",
            "private:*\t@ALL\t0\n",
            "secret:*\t@ALL\t1\n",
        ];

        $action = plugin_load('action', 's3presigned', true);
        $method = new ReflectionMethod($action, 'shouldSendCookies');

        $this->assertTrue($method->invoke($action, 'public:media', 'show', ''));
        $this->assertFalse($method->invoke($action, 'public:media', 'edit', ''));
        $this->assertFalse($method->invoke($action, 'public:media', 'denied', ''));
        $this->assertFalse($method->invoke($action, 'public:media', 'show', 12345));
        $this->assertFalse($method->invoke($action, 'public:nonexistent', 'show', ''));
        $this->assertFalse($method->invoke($action, 'private:media', 'show', ''));
        $this->assertFalse($method->invoke($action, 'secret:hidden', 'show', ''));
    }

    public function testSendCookiesForEntriesScopesMultiPathSameDomainAndCatchesThrowable()
    {
        $calls = [];
        $fakeHelper = new class ($calls) extends \helper_plugin_s3presigned {
            private $calls;
            public function __construct(&$calls)
            {
                $this->calls = &$calls;
            }
            public function sendCloudFrontCookies($domain, $resource, array $opts = [])
            {
                $this->calls[] = ['domain' => $domain, 'resource' => $resource, 'opts' => $opts];
                if ($resource === 'bad/*') {
                    throw new \ValueError('simulated php 8 setcookie ValueError');
                }
                return true;
            }
        };

        $action = new class ($fakeHelper) extends \action_plugin_s3presigned {
            private $fakeHelper;
            public function __construct($fakeHelper)
            {
                $this->fakeHelper = $fakeHelper;
            }
            public function loadHelper($name, $msg = true)
            {
                return $this->fakeHelper;
            }
        };

        $method = new ReflectionMethod($action, 'sendCookiesForEntries');
        $method->invoke($action, [
            ['domain' => 'cdn.example.com', 'path' => 'my videos/*'],
            ['domain' => 'cdn.example.com', 'path' => 'bad/*'],
            ['domain' => 'cdn.example.com', 'path' => 'docs/manual.pdf'],
            ['domain' => 'cdn.example.com', 'path' => 'my videos/*'], // exact duplicate
        ]);

        $this->assertCount(3, $calls, 'distinct paths on same domain are all processed even after ValueError');
        $this->assertSame('/my%20videos/', $calls[0]['opts']['cookie_path'] ?? null);
        $this->assertSame('/docs/', $calls[2]['opts']['cookie_path'] ?? null);
    }
}
