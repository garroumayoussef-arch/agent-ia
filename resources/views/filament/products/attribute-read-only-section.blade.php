<section aria-label="Attributs génériques — lecture seule" class="space-y-4">
    <h2 class="text-lg font-semibold">Attributs génériques — lecture seule</h2>
    @if ($error)
        <p role="alert">Impossible d’afficher les attributs génériques pour ce produit.</p>
    @elseif ($fields === [])
        <p>Aucun attribut générique admis et applicable à ce produit.</p>
    @else
        @foreach ($fields as $field)
            <dl class="space-y-1 rounded-lg border p-4">
                <dt class="font-semibold">{{ $field['label'] }}</dt>
                <dd>Code : {{ $field['code'] }} · Niveau : {{ $field['level'] }} · Type : {{ $field['input_type'] }}</dd>
                <dd>{{ $field['is_required'] ? 'Obligatoire' : 'Facultatif' }}</dd>
                @if ($field['options'] !== null)
                    <dd>Options : {{ json_encode($field['options'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) }}</dd>
                @endif
                <dt>Valeur brute</dt>
                <dd class="whitespace-pre-wrap">{{ ! $field['has_value_row'] ? 'Absence de ligne' : ($field['raw_value'] === null ? 'NULL' : ($field['raw_value'] === '' ? 'Chaîne vide (« »)' : $field['raw_value'])) }}</dd>
                <dt>État</dt>
                <dd>{{ $field['validation_state'] }}</dd>
            </dl>
        @endforeach
    @endif
</section>
