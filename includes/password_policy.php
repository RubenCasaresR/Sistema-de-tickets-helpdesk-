<?php

const PASSWORD_MIN_LENGTH = 8;
const PASSWORD_MAX_LENGTH = 72;

function validarPoliticaPassword(string $password): bool
{
    $longitud = strlen($password);

    return $longitud >= PASSWORD_MIN_LENGTH && $longitud <= PASSWORD_MAX_LENGTH;
}

function mensajePoliticaPassword(): string
{
    return 'La contrasena debe tener entre ' . PASSWORD_MIN_LENGTH . ' y ' . PASSWORD_MAX_LENGTH . ' caracteres.';
}
