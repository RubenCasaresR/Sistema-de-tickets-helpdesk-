<?php

const PASSWORD_MIN_LENGTH = 8;

function validarPoliticaPassword(string $password): bool
{
    return strlen($password) >= PASSWORD_MIN_LENGTH;
}

function mensajePoliticaPassword(): string
{
    return 'La contrasena debe tener al menos ' . PASSWORD_MIN_LENGTH . ' caracteres.';
}
