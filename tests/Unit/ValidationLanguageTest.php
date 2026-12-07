<?php

use App\Http\Requests\Libreria\StoreSaleRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

test('shared module validations use Spanish labels even on existing English installations', function (string $locale) {
    app()->setLocale($locale);
    $validator = Validator::make([
        'student' => ['name' => ''], 'payments' => [['amount' => 'abc']],
        'recipient' => ['name' => ''], 'roles' => [5, 5], 'codigo' => 'abc', 'from' => 'ayer',
        'academicItems' => [['amount' => '-1']], 'person' => ['email' => 'correo inválido'],
    ], [
        'student.name' => 'required', 'payments.*.amount' => 'numeric', 'recipient.name' => 'required',
        'roles.*' => 'distinct', 'codigo' => 'regex:/^[0-9]{6}$/', 'from' => 'date_format:Y-m-d',
        'academicItems.*.amount' => 'numeric|gt:0', 'person.email' => 'email:rfc',
    ]);

    $errors = $validator->errors();
    expect($errors->first('student.name'))->toBe('El campo nombre del alumno es obligatorio.');
    expect($errors->first('payments.0.amount'))->toBe('El campo importe del pago debe ser un número.');
    expect($errors->first('recipient.name'))->toBe('El campo nombre del destinatario es obligatorio.');
    expect($errors->first('roles.0'))->toBe('El campo rol contiene un valor repetido.');
    expect($errors->first('codigo'))->toBe('El formato del campo código de reapertura no es válido.');
    expect($errors->first('from'))->toBe('El campo fecha inicial debe tener el formato Y-m-d.');
    expect($errors->first('academicItems.0.amount'))->toBe('El campo importe del abono debe ser mayor que 0.');
    expect($errors->first('person.email'))->toBe('Introduce un correo electrónico válido en correo electrónico.');
})->with(['es', 'en']);

test('existing commercial messages retain priority while gaining Spanish nested field labels', function () {
    app()->setLocale('en');
    $validator = Validator::make([], ['client.name' => 'required'], (new StoreSaleRequest)->messages());

    expect($validator->errors()->first('client.name'))->toBe('Completa el campo nombre del cliente.');
    $validator = Validator::make(['archivo' => UploadedFile::fake()->create('arqueo.xlsx', 11000)], ['archivo' => 'file|max:10240']);
    expect($validator->errors()->first('archivo'))->toBe('Archivo del arqueo no debe superar 10240 kilobytes.');
});

test('validation exception summaries are fully Spanish for both singular and plural additional errors', function (string $locale) {
    app()->setLocale($locale);
    $validator = Validator::make([], ['name' => 'required', 'email' => 'required']);
    expect((new ValidationException($validator))->getMessage())->toBe('El campo nombre es obligatorio. (y 1 error más)');
    $validator = Validator::make([], ['name' => 'required', 'email' => 'required', 'reason' => 'required']);
    expect((new ValidationException($validator))->getMessage())->toBe('El campo nombre es obligatorio. (y 2 errores más)');
    $validator = Validator::make(['confirmed' => false], ['confirmed' => 'accepted']);
    expect($validator->errors()->first('confirmed'))->toBe('Confirma la operación para continuar.');
    expect(__('Profile updated.'))->toBe('Perfil actualizado.');
    expect(__('Are you sure you want to delete your account?'))->toBe('¿Seguro que deseas eliminar tu cuenta?');
})->with(['es', 'en']);
