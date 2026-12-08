<?php

declare(strict_types=1);

use Beziworld\Ksef\Exceptions\KsefException;
use Beziworld\Ksef\Facades\Ksef;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('grants, lists and revokes permissions of natural persons', function (): void {
    $captured = [];

    Http::fake(authFakes() + [
        API . '/permissions/persons/grants' => function (Request $request) use (&$captured) {
            $captured['grant'] = $request->data();

            return Http::response(['referenceNumber' => '20250626-EG-333C814000-C529F710D8-D2'], 202);
        },
        API . '/permissions/query/persons/grants*' => function (Request $request) use (&$captured) {
            $captured['query'] = ['url' => $request->url(), 'body' => $request->data()];

            return Http::response(['hasMore' => false, 'permissions' => [[
                'id' => '0c9a72e8-f344-457f-9c16-7c640eb60242',
                'authorizedIdentifier' => ['type' => 'Pesel', 'value' => '15062788702'],
                'authorIdentifier' => ['type' => 'Nip', 'value' => '5261040828'],
                'permissionScope' => 'InvoiceRead',
                'description' => 'Księgowość',
                'permissionState' => 'Active',
                'startDate' => '2026-11-04T10:00:00+00:00',
                'canDelegate' => false,
            ]]]);
        },
        API . '/permissions/common/grants/*' => Http::response(['referenceNumber' => '20250626-EG-333C814000-C529F710D8-D3'], 202),
        API . '/permissions/operations/*' => Http::response(['status' => ['code' => 200, 'description' => 'Operacja zakończona sukcesem']]),
    ]);

    $reference = Ksef::grantPersonPermissions('Pesel', '15062788702', ['InvoiceRead', 'InvoiceWrite', 'InvoiceRead'], 'Księgowość', 'Adam', 'Abacki');

    expect($reference)->toBe('20250626-EG-333C814000-C529F710D8-D2')
        ->and($captured['grant'])->toBe([
            'subjectIdentifier' => ['type' => 'Pesel', 'value' => '15062788702'],
            'permissions' => ['InvoiceRead', 'InvoiceWrite'],
            'description' => 'Księgowość',
            'subjectDetails' => ['subjectDetailsType' => 'PersonByIdentifier', 'personById' => ['firstName' => 'Adam', 'lastName' => 'Abacki']],
        ])
        ->and(Ksef::permissionOperation($reference)->isSuccessful())->toBeTrue();

    $page = Ksef::queryPersonPermissions(filters: ['permissionState' => 'Active'], pageSize: 500);
    $permission = $page->permissions[0];

    expect($captured['query']['url'])->toContain('pageOffset=0&pageSize=100')
        ->and($captured['query']['body'])->toBe(['queryType' => 'PermissionsGrantedInCurrentContext', 'permissionState' => 'Active'])
        ->and($page->hasMore)->toBeFalse()
        ->and($permission->id)->toBe('0c9a72e8-f344-457f-9c16-7c640eb60242')
        ->and($permission->permissionScope)->toBe('InvoiceRead')
        ->and($permission->authorizedIdentifier)->toBe('15062788702')
        ->and($permission->authorIdentifierType)->toBe('Nip')
        ->and($permission->isActive())->toBeTrue()
        ->and($permission->startDate?->toDateString())->toBe('2026-11-04')
        ->and(Ksef::revokePermission($permission->id))->toBe('20250626-EG-333C814000-C529F710D8-D3');

    Http::assertSent(static fn(Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === API . '/permissions/common/grants/0c9a72e8-f344-457f-9c16-7c640eb60242');
});

it('requires the person details and reports failed operations', function (): void {
    Http::fake(authFakes() + [
        API . '/permissions/operations/*' => Http::sequence()
            ->push(['status' => ['code' => 100, 'description' => 'Operacja przyjęta do realizacji']])
            ->push(['status' => ['code' => 420, 'description' => 'Użyte poświadczenia nie mają uprawnień do wykonania tej operacji', 'details' => ['Brak uprawnienia CredentialsManage']]]),
    ]);

    expect(fn() => Ksef::grantPersonPermissions('Fingerprint', str_repeat('A', 64), ['InvoiceRead'], 'Biuro rachunkowe'))
        ->toThrow(KsefException::class, 'first and last name');

    $pending = Ksef::permissionOperation('20250626-EG-333C814000-C529F710D8-D2');
    $failed = Ksef::permissionOperation('20250626-EG-333C814000-C529F710D8-D2');

    expect($pending->isProcessing())->toBeTrue()
        ->and($failed->isFailed())->toBeTrue()
        ->and($failed->code)->toBe(420)
        ->and($failed->details)->toBe(['Brak uprawnienia CredentialsManage']);
});
