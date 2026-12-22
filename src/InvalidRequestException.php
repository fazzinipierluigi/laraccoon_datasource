<?php
/**
 * @author Pierluigi Fazzini <fazzinipierluigi@gmail.com>
 */

namespace Fazzinipierluigi\LaraccoonDatasource;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Thrown when the grid request is not acceptable (unknown field, unknown or
 * disallowed operator, malformed value...). Laravel renders it as a 422 JSON
 * response shaped like a validation error: {message, errors}.
 */
class InvalidRequestException extends HttpException
{
    /** @var array<string, string[]> */
    private array $errors;

    /**
     * @param  array<string, string|string[]>  $errors  path => message(s)
     */
    public function __construct(array $errors, string $message = 'The given data was invalid.')
    {
        $this->errors = array_map(fn ($m) => (array)$m, $errors);
        parent::__construct(422, $message);
    }

    /** @return array<string, string[]> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function render($request = null): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->getMessage(),
            'errors'  => $this->errors,
        ], 422);
    }
}
