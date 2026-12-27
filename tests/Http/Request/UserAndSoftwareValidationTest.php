<?php

namespace NAV\OnlineInvoice\Tests\Http\Request;

use NAV\OnlineInvoice\Http\Request;
use NAV\OnlineInvoice\Http\Request\Header;
use NAV\OnlineInvoice\Http\Request\SoftwareAwareRequest;
use NAV\OnlineInvoice\Http\Request\TokenExchangeRequest;
use NAV\OnlineInvoice\Http\Request\UserAwareRequest;
use NAV\OnlineInvoice\Providers\CompactDataProvider;
use NAV\OnlineInvoice\Serializer\Encoder\RequestEncoder;
use NAV\OnlineInvoice\Serializer\Normalizers\HeaderNormalizer;
use NAV\OnlineInvoice\Serializer\Normalizers\RequestNormalizer;
use NAV\OnlineInvoice\Serializer\Normalizers\SoftwareNormalizer;
use NAV\OnlineInvoice\Serializer\Normalizers\TokenExchangeRequestNormalizer;
use NAV\OnlineInvoice\Serializer\Normalizers\UserNormalizer;
use NAV\OnlineInvoice\Validator\XSDValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Validation;

/**
 * Every request validates its User and Software. Their mapping in lib/Resources/validator/validation.xml
 * follows UserHeaderType (common.xsd) and SoftwareType (invoiceApi.xsd).
 */
class UserAndSoftwareValidationTest extends TestCase
{
    private CompactDataProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new CompactDataProvider(__DIR__.'/../../Fixtures/compact_data_provider_info.json');
    }

    public static function requestClasses(): iterable
    {
        foreach (glob(__DIR__.'/../../../lib/Http/Request/*Request.php') as $file) {
            $name = basename($file, '.php');
            $class = Request::class.'\\'.$name;

            if (is_subclass_of($class, UserAwareRequest::class) && is_subclass_of($class, SoftwareAwareRequest::class)) {
                yield $name => [$class];
            }
        }
    }

    #[DataProvider('requestClasses')]
    public function testEveryRequestValidatesUserAndSoftware(string $class): void
    {
        $request = $this->createRequest($class);
        $this->assertSame([], self::violatedUserAndSoftwarePaths($request));

        $request->getUser()->setLogin('login');
        $request->getSoftware()->setId('HU12345678-TEST01');
        $this->assertSame(['user.login', 'software.id'], self::violatedUserAndSoftwarePaths($request));
    }

    public static function values(): iterable
    {
        // path => [accepted values, rejected values]
        $values = [
            'user.login' => [['abcdef', 'Abcdefghijk1234'], ['', 'abcde', 'Abcdefghijk12345', 'test-login', "testlogin\n"]],
            'user.taxNumber' => [['12345678', '12345678-2-41'], ['', '1234567', 'HU12345678']],
            'software.id' => [['HU12345678-TEST001'], ['', 'HU12345678-TEST01', 'HU12345678-TEST0001', 'hu12345678-test001']],
            'software.name' => [[str_repeat('é', 50)], ['', ' ', str_repeat('é', 51)]],
            'software.operation' => [['LOCAL_SOFTWARE', 'ONLINE_SERVICE'], ['', 'local_software']],
            'software.mainVersion' => [[str_repeat('1', 15)], ['', ' ', str_repeat('1', 16)]],
            'software.devName' => [[str_repeat('é', 512)], ['', ' ', str_repeat('é', 513)]],
            'software.devContact' => [[str_repeat('x', 200)], ['', ' ', str_repeat('x', 201)]],
            // optional, SoftwareNormalizer leaves out null and ''
            // the XSD accepts any two capital letters, also codes that are not in ISO 3166 (XK)
            'software.devCountryCode' => [[null, '', 'HU', 'XK'], ['hu', 'H', 'HUN']],
            'software.devTaxNumber' => [[null, '', str_repeat('1', 50)], [' ', str_repeat('1', 51)]],
        ];

        foreach ($values as $path => [$accepted, $rejected]) {
            foreach ($accepted as $value) {
                yield [$path, $value, true];
            }
            foreach ($rejected as $value) {
                yield [$path, $value, false];
            }
        }
    }

    #[DataProvider('values')]
    public function testMappingAgreesWithTheSchema(string $path, ?string $value, bool $accepted): void
    {
        [$object, $field] = explode('.', $path);

        $request = $this->createRequest(TokenExchangeRequest::class);
        $request->{'get'.ucfirst($object)}()->{'set'.ucfirst($field)}($value);

        $this->assertSame($accepted ? [] : [$path], self::violatedUserAndSoftwarePaths($request));
        $this->assertSame($accepted, $this->isValidAgainstApiSchema($request));
    }

    private function createRequest(string $class): Request
    {
        $header = new Header();
        $header->setTimestamp(new \DateTimeImmutable('2024-01-15 10:00:00 UTC'));

        $request = new $class();
        $request->setRequestId('RID1');
        $request->setHeader($header);
        $request->setUser($this->provider->getUser());
        $request->setSoftware($this->provider->getSoftware());

        return $request;
    }

    /**
     * @return list<string> without the paths of the request's own fields, which are not set here
     */
    private static function violatedUserAndSoftwarePaths(Request $request): array
    {
        $validator = Validation::createValidatorBuilder()
            ->addXmlMapping(__DIR__.'/../../../lib/Resources/validator/validation.xml')
            ->getValidator();

        $paths = [];
        foreach ($validator->validate($request, null, ['v3.0']) as $violation) {
            if (preg_match('/^(user|software)\./', $violation->getPropertyPath())) {
                $paths[] = $violation->getPropertyPath();
            }
        }

        return array_values(array_unique($paths));
    }

    private function isValidAgainstApiSchema(TokenExchangeRequest $request): bool
    {
        $requestNormalizer = new RequestNormalizer($this->provider);
        $serializer = new Serializer([
            $requestNormalizer,
            new TokenExchangeRequestNormalizer($requestNormalizer),
            new UserNormalizer($this->provider),
            new SoftwareNormalizer(),
            new HeaderNormalizer(),
        ], [new RequestEncoder()]);

        $validator = new XSDValidator(__DIR__.'/../../Fixtures/invoice_api_catalog.xsd');
        $validator->validate($serializer->serialize($request, 'request'));

        return [] === $validator->getErrors();
    }
}
