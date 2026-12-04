<?php

namespace Utils\Http;

use BackedEnum;
use Doctrine\ORM\EntityManagerInterface;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use User\Entity\Regular;

abstract class ActionController
{
    private const ACTION_PATTERN = '/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/';

    private ?Regular $regular = null;
    private bool $regularLoaded = false;

    public function __construct(protected EntityManagerInterface $entityManager, protected ?array $user = null)
    {
    }

    final public function handle(string $action, Request $request): Response
    {
        try {
            [$method, $attribute] = $this->resolveAction($action);
            if ($request->method !== $attribute->method) {
                throw new HttpException(405, 'Méthode non autorisée');
            }
            $this->authorize($attribute);
            if ($attribute->csrf && !Csrf::isValid($this->csrfKey($attribute), $request->header('X-CSRF-Token') ?? $this->stringOrNull($request->body['_csrf'] ?? null))) {
                throw new HttpException(403, 'Session expirée : rechargez la page.');
            }
            $result = $method->invokeArgs($this, $this->bindArguments($method, $request));
            return $result instanceof Response ? $result : Response::success($result);
        } catch (HttpException $e) {
            return Response::failure($e->data ?? $e->getMessage(), $e->status);
        } catch (\Throwable $e) {
            error_log(sprintf('%s::%s : %s (%s:%d)', static::class, $action, $e->getMessage(), $e->getFile(), $e->getLine()));
            return Response::failure('Erreur interne', 500);
        }
    }

    protected function userId(): int
    {
        $id = $this->currentUserId();
        if ($id === null) {
            throw new HttpException(401, 'Connexion requise');
        }
        return $id;
    }

    protected function regular(): ?Regular
    {
        if (!$this->regularLoaded) {
            $this->regularLoaded = true;
            $id = $this->currentUserId();
            $this->regular = $id === null ? null : $this->entityManager->getRepository(Regular::class)->find($id);
        }
        return $this->regular;
    }

    protected function isAdmin(): bool
    {
        return $this->regular()?->getIsAdmin() === true;
    }

    protected function hasRole(string $role): bool
    {
        return $this->regular()?->hasRole($role) === true;
    }

    private function currentUserId(): ?int
    {
        $id = $this->user['id'] ?? null;
        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    private function resolveAction(string $action): array
    {
        $unknown = new HttpException(404, 'Action inconnue');
        if (!preg_match(self::ACTION_PATTERN, $action)) {
            throw $unknown;
        }
        $name = lcfirst(str_replace('_', '', ucwords($action, '_')));
        if (!method_exists($this, $name)) {
            throw $unknown;
        }
        $method = new ReflectionMethod($this, $name);
        $attributes = $method->getAttributes(Action::class);
        if (
            !$attributes || !$method->isPublic() || $method->isStatic()
            || $method->getDeclaringClass()->getName() === self::class
            || strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $method->getName())) !== $action
        ) {
            throw $unknown;
        }
        return [$method, $attributes[0]->newInstance()];
    }

    private function authorize(Action $attribute): void
    {
        if ($attribute->access === Access::Public && !$attribute->roles) {
            return;
        }
        $this->userId();
        if ($attribute->access === Access::Admin && !$this->isAdmin()) {
            throw HttpException::forbidden();
        }
        if ($attribute->roles && !array_filter($attribute->roles, fn(string $role) => $this->hasRole($role))) {
            throw HttpException::forbidden();
        }
    }

    private function csrfKey(Action $attribute): string
    {
        return $attribute->access === Access::Admin ? Csrf::ADMIN : Csrf::SITE;
    }

    private function bindArguments(ReflectionMethod $method, Request $request): array
    {
        $input = $request->input();
        $arguments = [];
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && $type->getName() === Request::class) {
                $arguments[] = $request;
                continue;
            }
            $key = $this->inputKey($parameter->getName(), $input);
            if ($key === null || ($input[$key] === '' && $parameter->allowsNull() && $this->typeName($parameter) !== 'string')) {
                if ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                    continue;
                }
                if ($parameter->allowsNull()) {
                    $arguments[] = null;
                    continue;
                }
                throw HttpException::badRequest('Paramètre manquant : ' . $parameter->getName());
            }
            $arguments[] = $this->coerce($parameter, $input[$key]);
        }
        return $arguments;
    }

    private function inputKey(string $name, array $input): ?string
    {
        if (array_key_exists($name, $input)) {
            return $name;
        }
        $snake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
        return array_key_exists($snake, $input) ? $snake : null;
    }

    private function typeName(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        if ($type === null) {
            return 'mixed';
        }
        if (!$type instanceof ReflectionNamedType) {
            throw new \LogicException('Type composé non géré pour le paramètre ' . $parameter->getName());
        }
        return $type->getName();
    }

    private function coerce(ReflectionParameter $parameter, mixed $value): mixed
    {
        $name = $parameter->getName();
        $invalid = HttpException::badRequest('Paramètre invalide : ' . $name);
        $type = $this->typeName($parameter);

        if ($value === null) {
            if ($parameter->allowsNull()) {
                return null;
            }
            throw $invalid;
        }

        switch ($type) {
            case 'mixed':
                return $value;
            case 'int':
                if (is_int($value)) {
                    return $value;
                }
                if (is_string($value) && preg_match('/^-?\d{1,18}$/', $value)) {
                    return (int) $value;
                }
                throw $invalid;
            case 'float':
                if (is_int($value) || is_float($value)) {
                    return (float) $value;
                }
                if (is_string($value) && is_numeric($value) && is_finite((float) $value)) {
                    return (float) $value;
                }
                throw $invalid;
            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                $normalized = is_scalar($value) ? strtolower((string) $value) : null;
                return match ($normalized) {
                    '1', 'true', 'on' => true,
                    '0', 'false', 'off', '' => false,
                    default => throw $invalid,
                };
            case 'string':
                if (is_string($value)) {
                    return $value;
                }
                if (is_int($value) || is_float($value)) {
                    return (string) $value;
                }
                throw $invalid;
            case 'array':
                if (is_array($value)) {
                    return $value;
                }
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                }
                throw $invalid;
        }

        if (is_subclass_of($type, BackedEnum::class) && (is_string($value) || is_int($value))) {
            $backing = (new \ReflectionEnum($type))->getBackingType()?->getName();
            if ($backing === 'int') {
                if (is_string($value) && !preg_match('/^-?\d{1,18}$/', $value)) {
                    throw $invalid;
                }
                $value = (int) $value;
            } else {
                $value = (string) $value;
            }
            return $type::tryFrom($value) ?? throw $invalid;
        }

        throw new \LogicException('Type non géré pour le paramètre ' . $name . ' : ' . $type);
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
