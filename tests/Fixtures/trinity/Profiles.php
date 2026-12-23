<?php
namespace Fixtures\Trinity;

/**
 * E-83 trinity-collapse golden corpus: the same read → mutate → save
 * trinity for one entity in two ORM spellings — Active Record (static
 * find, property assign, save()) and Doctrine (em->find, setName
 * setter, em->flush). Uncollapsed the two bodies differ in three
 * statement shapes (PropertyAssign vs MethodCall, save vs flush) and
 * merge at best as a loose near-dup; TrinityCollapser rewrites each
 * trinity to the single canonical __DB_UPSERT__(__DB_T_user) statement
 * so the pair lands structurally identical (once-193).
 */
class ProfileService
{
    private $em;

    public function renameActiveRecord($id, $name)
    {
        $started = microtime(true);
        $user = User::find($id);
        $user->name = $name;
        $user->save();
        $audit = ['spelling' => 'active_record'];
        return ['name' => $user->name, 'audit' => $audit, 'took' => $started];
    }

    public function renameDoctrine($id, $name)
    {
        $started = microtime(true);
        $user = $this->em->find(User::class, $id);
        $user->setName($name);
        $this->em->flush();
        $audit = ['spelling' => 'doctrine_orm'];
        return ['name' => $user->name, 'audit' => $audit, 'took' => $started];
    }
}
