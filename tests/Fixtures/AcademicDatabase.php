<?php

use Illuminate\Database\Connection;

function prepareAcademicCatalog(Connection $db): void
{
    $db->statement("ATTACH DATABASE ':memory:' AS academico");
    $db->statement('CREATE TABLE academico.grados (id INTEGER PRIMARY KEY, codigo TEXT UNIQUE, nombre TEXT)');
    $db->statement('CREATE TABLE academico.especialidades (id INTEGER PRIMARY KEY, nombre TEXT)');
    $db->statement('CREATE TABLE academico.secciones (id INTEGER PRIMARY KEY, codigo TEXT)');
    $db->statement('CREATE TABLE academico.matriculas (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER, anio INTEGER, grado_id INTEGER, especialidad_id INTEGER, especialidad_origen_texto TEXT, seccion TEXT, seccion_id INTEGER, estado TEXT DEFAULT \'pendiente\', UNIQUE (student_id, anio))');
    foreach (['G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8', 'G9', 'B1', 'B2', 'B3', 'PARV4', 'PARV5', 'PARV6'] as $index => $code) {
        $db->table('academico.grados')->insert(['id' => $index + 1, 'codigo' => $code, 'nombre' => $code]);
    }
    foreach ([1 => 'Comunicaciones', 2 => 'Salud', 3 => 'Desarrollo de Software', 4 => 'Diseño Gráfico', 5 => 'Electromecánica', 6 => 'Electrónica', 99 => 'General'] as $id => $name) {
        $db->table('academico.especialidades')->insert(['id' => $id, 'nombre' => $name]);
    }
}
