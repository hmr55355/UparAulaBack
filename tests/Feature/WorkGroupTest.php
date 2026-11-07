<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Grade;
use App\Models\GradeColumn;
use App\Models\GradeConvention;
use App\Models\GradeSection;
use App\Models\Group;
use App\Models\GroupSubject;
use App\Models\Institution;
use App\Models\InstitutionTeacher;
use App\Models\Period;
use App\Models\PeriodFinal;
use App\Models\Student;
use App\Models\StudentGroup;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkGroupTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private GroupSubject $groupSubject;

    private Period $period;

    private GradeColumn $column;

    /** @var Student[] */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $institution = Institution::create([
            'name' => 'Colegio Test', 'city' => 'Cali', 'department' => 'Valle',
            'min_passing_grade' => 6.0, 'created_by' => $this->teacher->id,
        ]);
        $academicYear = AcademicYear::create([
            'institution_id' => $institution->id, 'year' => 2026,
            'start_date' => '2026-01-20', 'end_date' => '2026-11-28',
        ]);
        $this->period = Period::create([
            'academic_year_id' => $academicYear->id, 'number' => 1, 'name' => 'Primer Período',
            'start_date' => '2026-01-20', 'end_date' => '2026-03-20', 'is_active' => true,
        ]);
        $group = Group::create([
            'institution_id' => $institution->id, 'academic_year_id' => $academicYear->id,
            'name' => '10-1', 'grade_level' => '10',
        ]);
        $subject = Subject::create(['institution_id' => $institution->id, 'name' => 'Matemáticas']);
        $this->groupSubject = GroupSubject::create([
            'group_id' => $group->id, 'subject_id' => $subject->id, 'user_id' => $this->teacher->id,
            'institution_id' => $institution->id, 'academic_year_id' => $academicYear->id,
        ]);
        InstitutionTeacher::create([
            'institution_id' => $institution->id, 'user_id' => $this->teacher->id, 'role' => 'teacher', 'status' => 'active',
        ]);

        foreach (['Ana', 'Beto', 'Carla', 'Dario'] as $name) {
            $student = Student::create(['institution_id' => $institution->id, 'first_name' => $name, 'last_name' => 'Test']);
            StudentGroup::create([
                'student_id' => $student->id, 'group_id' => $group->id, 'academic_year_id' => $academicYear->id,
                'enrollment_date' => '2026-01-20', 'status' => 'activo',
            ]);
            $this->students[] = $student;
        }

        $section = GradeSection::create([
            'group_subject_id' => $this->groupSubject->id, 'period_id' => $this->period->id,
            'name' => 'Trabajos', 'weight' => 100, 'final_calculation' => 'weighted_avg',
        ]);
        $this->column = GradeColumn::create([
            'grade_section_id' => $section->id, 'group_subject_id' => $this->groupSubject->id, 'period_id' => $this->period->id,
            'column_type' => 'manual', 'name' => 'Exposición', 'short_name' => 'Exp', 'weight' => 100,
        ]);
    }

    private function sync(array $groups)
    {
        return $this->actingAs($this->teacher, 'sanctum')
            ->putJson("/api/grade-columns/{$this->column->id}/work-groups", ['groups' => $groups]);
    }

    private function scoreOf(Student $student): ?float
    {
        $score = Grade::where('student_id', $student->id)->where('grade_column_id', $this->column->id)->value('score');

        return $score === null ? null : (float) $score;
    }

    public function test_group_grade_is_copied_to_every_member_and_recalculates_the_final(): void
    {
        [$ana, $beto, $carla] = $this->students;

        $this->sync([
            ['name' => 'Grupo 1', 'student_ids' => [$ana->id, $beto->id], 'score' => 8.5],
            ['name' => 'Grupo 2', 'student_ids' => [$carla->id], 'score' => null],
        ])->assertOk()->assertJsonPath('grades_updated', 2)->assertJsonCount(2, 'data');

        $this->assertSame(8.5, $this->scoreOf($ana));
        $this->assertSame(8.5, $this->scoreOf($beto));
        $this->assertNull($this->scoreOf($carla));
        $this->assertEquals(8.5, (float) PeriodFinal::where('student_id', $ana->id)->value('period_final'));

        // La planilla trae los grupos de la actividad.
        $this->actingAs($this->teacher, 'sanctum')
            ->getJson("/api/grades?groupSubjectId={$this->groupSubject->id}&periodId={$this->period->id}")
            ->assertOk()
            ->assertJsonPath("work_groups.{$this->column->id}.0.name", 'Grupo 1')
            ->assertJsonPath("work_groups.{$this->column->id}.0.student_ids", [$ana->id, $beto->id]);
    }

    public function test_an_unchanged_group_grade_keeps_a_members_individual_grade_and_only_reaches_new_members(): void
    {
        [$ana, $beto, $carla] = $this->students;
        $groupId = $this->sync([['name' => 'G1', 'student_ids' => [$ana->id, $beto->id], 'score' => 8.0]])->json('data.0.id');

        // El docente le cambia la nota a Beto en la planilla.
        Grade::where('student_id', $beto->id)->where('grade_column_id', $this->column->id)->update(['score' => 6.0]);

        $this->sync([['id' => $groupId, 'name' => 'G1', 'student_ids' => [$ana->id, $beto->id, $carla->id], 'score' => 8.0]])
            ->assertOk()->assertJsonPath('grades_updated', 1);
        $this->assertSame(6.0, $this->scoreOf($beto));
        $this->assertSame(8.0, $this->scoreOf($carla));

        // Cambiar la nota del grupo sí se la reescribe a todos.
        $this->sync([['id' => $groupId, 'name' => 'G1', 'student_ids' => [$ana->id, $beto->id, $carla->id], 'score' => 9.0]])
            ->assertOk()->assertJsonPath('grades_updated', 3);
        $this->assertSame(9.0, $this->scoreOf($beto));
    }

    public function test_a_student_can_move_between_groups_and_removed_groups_are_deleted(): void
    {
        [$ana, $beto] = $this->students;
        $ids = collect($this->sync([
            ['name' => 'G1', 'student_ids' => [$ana->id]],
            ['name' => 'G2', 'student_ids' => [$beto->id]],
        ])->json('data'))->pluck('id');

        $this->sync([['id' => $ids[1], 'name' => 'G2', 'student_ids' => [$beto->id, $ana->id]]])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.student_ids', [$ana->id, $beto->id]);
        $this->assertDatabaseMissing('work_groups', ['id' => $ids[0]]);
    }

    public function test_group_grade_accepts_the_teachers_conventions(): void
    {
        [$ana] = $this->students;
        $convention = GradeConvention::create(['user_id' => $this->teacher->id, 'code' => 'Ok', 'label' => 'Cumplió', 'value' => 10]);

        $this->sync([['name' => 'G1', 'student_ids' => [$ana->id], 'convention_id' => $convention->id]])->assertOk();

        $this->assertDatabaseHas('grades', ['student_id' => $ana->id, 'convention_id' => $convention->id, 'score' => 10]);
    }

    public function test_invalid_payloads_are_rejected(): void
    {
        [$ana] = $this->students;
        $stranger = Student::create(['institution_id' => $this->groupSubject->institution_id, 'first_name' => 'X', 'last_name' => 'Y']);

        $this->sync([['name' => 'G1', 'student_ids' => [$ana->id]], ['name' => 'G2', 'student_ids' => [$ana->id]]])->assertStatus(422);
        $this->sync([['name' => 'G1', 'student_ids' => [$stranger->id]]])->assertStatus(422);
        $this->sync([['name' => 'G1', 'student_ids' => [$ana->id], 'score' => 11]])->assertStatus(422);

        $this->period->update(['is_closed' => true]);
        $this->sync([['name' => 'G1', 'student_ids' => [$ana->id]]])->assertStatus(422);
    }

    public function test_another_teacher_cannot_manage_the_groups(): void
    {
        $other = User::factory()->create();
        InstitutionTeacher::create([
            'institution_id' => $this->groupSubject->institution_id, 'user_id' => $other->id, 'role' => 'teacher', 'status' => 'active',
        ]);

        $this->actingAs($other, 'sanctum')
            ->putJson("/api/grade-columns/{$this->column->id}/work-groups", ['groups' => []])
            ->assertForbidden();
    }

    private function phase(string $name, ?int $setId = null): GradeColumn
    {
        $id = $this->actingAs($this->teacher, 'sanctum')->postJson('/api/grade-columns', [
            'grade_section_id' => $this->column->grade_section_id, 'column_type' => 'manual', 'name' => $name,
            'weight_mode' => 'automatic', 'work_group_set_id' => $setId,
        ])->assertCreated()->json('data.id');

        return GradeColumn::findOrFail($id);
    }

    public function test_several_activities_share_the_same_groups_with_their_own_grade(): void
    {
        [$ana, $beto, $carla, $dario] = $this->students;
        $groups = $this->actingAs($this->teacher, 'sanctum')->putJson("/api/grade-columns/{$this->column->id}/work-groups", [
            'set_id' => null,
            'set_name' => 'Proyecto feria',
            'groups' => [
                ['name' => 'Grupo 1', 'student_ids' => [$ana->id, $beto->id], 'score' => 8.0],
                ['name' => 'Los cracks', 'student_ids' => [$carla->id], 'score' => 6.0],
            ],
        ])->assertOk()->json('data');
        $setId = $groups[0]['set_id'];

        // Fase 2: nace con los mismos grupos y sin notas.
        $phase2 = $this->phase('Fase 2', $setId);
        $this->assertSame($setId, $phase2->work_group_set_id);
        $this->actingAs($this->teacher, 'sanctum')
            ->getJson("/api/grades?groupSubjectId={$this->groupSubject->id}&periodId={$this->period->id}")
            ->assertOk()
            ->assertJsonPath("work_groups.{$phase2->id}.1.name", 'Los cracks')
            ->assertJsonPath("work_groups.{$phase2->id}.1.score", null)
            ->assertJsonPath('work_group_sets.0.name', 'Proyecto feria')
            ->assertJsonPath('work_group_sets.0.column_ids', [$this->column->id, $phase2->id]);

        // Nota de la fase 2 por grupo: no toca la de la fase 1.
        $this->actingAs($this->teacher, 'sanctum')->putJson("/api/grade-columns/{$phase2->id}/work-groups", [
            'set_id' => $setId,
            'groups' => [
                ['id' => $groups[0]['id'], 'name' => 'Grupo 1', 'student_ids' => [$ana->id, $beto->id], 'score' => 9.5],
                ['id' => $groups[1]['id'], 'name' => 'Los cracks', 'student_ids' => [$carla->id, $dario->id], 'score' => 7.0],
            ],
        ])->assertOk()->assertJsonPath('grades_updated', 4);
        $this->assertSame(8.0, $this->scoreOf($ana));
        $this->assertSame(9.5, (float) Grade::where('student_id', $ana->id)->where('grade_column_id', $phase2->id)->value('score'));
        // Darío entró a "Los cracks" desde la fase 2: también recibe la nota que el grupo tenía en la fase 1.
        $this->assertSame(6.0, $this->scoreOf($dario));

        // Quitar los grupos de una actividad no borra el conjunto si otra lo usa.
        $this->actingAs($this->teacher, 'sanctum')->putJson("/api/grade-columns/{$phase2->id}/work-groups", ['groups' => []])->assertOk();
        $this->assertNull($phase2->fresh()->work_group_set_id);
        $this->assertDatabaseHas('work_group_sets', ['id' => $setId]);
        $this->sync([])->assertOk();
        $this->assertDatabaseMissing('work_group_sets', ['id' => $setId]);

        // Sin nombre, las agrupaciones nuevas se numeran: Grupo 1, Grupo 2…
        $first = $this->sync([['name' => 'Equipo 1', 'student_ids' => [$ana->id]]])->json('data.0.set_id');
        $this->actingAs($this->teacher, 'sanctum')->putJson("/api/grade-columns/{$phase2->id}/work-groups", [
            'set_id' => null, 'groups' => [['name' => 'Equipo 1', 'student_ids' => [$beto->id]]],
        ])->assertOk();
        $this->assertSame(['Grupo 1', 'Grupo 2'], \App\Models\WorkGroupSet::orderBy('id')->pluck('name')->all());
        $this->assertNotNull($first);
    }

    public function test_deleting_an_activity_rescales_the_other_weights_and_recalculates_finals(): void
    {
        [$ana] = $this->students;
        $this->column->update(['weight' => 20]);
        $b = GradeColumn::create([
            'grade_section_id' => $this->column->grade_section_id, 'group_subject_id' => $this->groupSubject->id,
            'period_id' => $this->period->id, 'column_type' => 'manual', 'name' => 'Taller', 'weight' => 30, 'sort_order' => 1,
        ]);
        $c = GradeColumn::create([
            'grade_section_id' => $this->column->grade_section_id, 'group_subject_id' => $this->groupSubject->id,
            'period_id' => $this->period->id, 'column_type' => 'manual', 'name' => 'Quiz', 'weight' => 50, 'sort_order' => 2,
        ]);
        foreach ([[$this->column, 2.0], [$b, 6.0], [$c, 9.0]] as [$column, $score]) {
            Grade::create([
                'student_id' => $ana->id, 'grade_column_id' => $column->id, 'group_subject_id' => $this->groupSubject->id,
                'period_id' => $this->period->id, 'score' => $score, 'registered_by' => $this->teacher->id,
            ]);
        }

        // Con notas pide confirmación; confirmada, reparte su 20 % en proporción (30/50 → 37.5/62.5).
        $this->actingAs($this->teacher, 'sanctum')->deleteJson("/api/grade-columns/{$this->column->id}")->assertStatus(409);
        $this->actingAs($this->teacher, 'sanctum')->deleteJson("/api/grade-columns/{$this->column->id}?confirm=1")->assertOk();

        $this->assertDatabaseMissing('grade_columns', ['id' => $this->column->id]);
        $this->assertEquals(37.5, (float) $b->fresh()->weight);
        $this->assertEquals(62.5, (float) $c->fresh()->weight);
        // Definitiva sin la actividad borrada: 6×37.5 % + 9×62.5 % = 7.9 (antes 6.7).
        $this->assertEqualsWithDelta(7.9, (float) PeriodFinal::where('student_id', $ana->id)->value('period_final'), 0.051);

        // Pesos iguales siguen iguales.
        $d = GradeColumn::create([
            'grade_section_id' => $b->grade_section_id, 'group_subject_id' => $this->groupSubject->id,
            'period_id' => $this->period->id, 'column_type' => 'manual', 'name' => 'Extra', 'weight' => 0, 'sort_order' => 3,
        ]);
        \App\Models\GradeSection::find($b->grade_section_id)->distributeWeightsEqually();
        $this->actingAs($this->teacher, 'sanctum')->deleteJson("/api/grade-columns/{$d->id}")->assertOk();
        $this->assertEquals(100.0, (float) GradeColumn::where('grade_section_id', $b->grade_section_id)->sum('weight'));
        $this->assertEquals(50.0, (float) $b->fresh()->weight);
    }
}
