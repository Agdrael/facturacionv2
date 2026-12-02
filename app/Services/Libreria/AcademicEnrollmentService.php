<?php

namespace App\Services\Libreria;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

class AcademicEnrollmentService
{
    public function query(int $balanceYear): Builder
    {
        return DB::connection('plataforma')->table('academico.matriculas as matricula')
            ->join('academico.grados as grado', 'grado.id', '=', 'matricula.grado_id')
            ->leftJoin('academico.especialidades as especialidad', 'especialidad.id', '=', 'matricula.especialidad_id')
            ->leftJoin('academico.secciones as seccion', 'seccion.id', '=', 'matricula.seccion_id')
            ->where('matricula.anio', SchoolYear::display($balanceYear))->where('matricula.estado', '<>', 'anulada')
            ->select(['matricula.student_id', 'matricula.anio as academic_year', 'grado.id as grade_id', 'grado.codigo as grade_code', 'grado.nombre as grade_name'])
            ->selectRaw("COALESCE(especialidad.nombre, matricula.especialidad_origen_texto, '') as specialty")
            ->selectRaw("COALESCE(NULLIF(TRIM(matricula.seccion), ''), seccion.codigo) as section");
    }

    public function find(string $studentId, int $balanceYear): ?stdClass
    {
        return $this->query($balanceYear)->where('matricula.student_id', $studentId)->first();
    }

    public static function accountGradeLabel(string $code): ?string
    {
        if (preg_match('/^[GB]([1-9])$/', $code, $matches)) {
            return $matches[1].'°';
        }
        if (preg_match('/^PARV([456])$/', $code, $matches)) {
            return 'Parvularia '.$matches[1];
        }

        return null;
    }
}
