<br><span class="small">
Departamento: {{ $internal['department_name'] }}<br>
Solicita: {{ $internal['requester_name'] }} · {{ $internal['requester_code'] ?? $internal['requester_id'] }}<br>
Autoriza: {{ $internal['authorizer_name'] }} · {{ $internal['authorizer_code'] ?? $internal['authorizer_id'] }}
@if ($internal['observation'])<br>Observación: {!! nl2br(e($internal['observation'])) !!}@endif
</span>
