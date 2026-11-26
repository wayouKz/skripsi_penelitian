<?php

namespace App\Http\Controllers\Admin\ManajemenAplikasi;

use Inertia\Inertia;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Models\WAHYU\MGuru;
use Illuminate\Support\Facades\Hash;

class KelolaUserController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/ManajemenAplikasi/Kelola User/KelolaUser');
    }

    public function getUser(){
        $data = User::with('role')->get();

        if($data->isEmpty()){
            $json = ["data" => $data, "success" => false];
        }else{
            $json = ["data" => $data, "success" => true];
        }
        return response()->json($json);
    }

    public function resetPassword(Request $request){
        $nip = $request->nip;
        $userId = $request->id;
        $data = User::where('name', '!=', 'superadmin');
        if($nip == null){
            $data->where('id', $userId);
        }else if($nip){
            $data->where('nip', $nip);
        }

        $data = $data->first();

        $value = $nip !== null ? $nip : "user123";
        if($data){
            $data->update([
                'password' => Hash::make($value)
            ]);
            $json = ["msg" => "Berhasil Mereset Password " . $data->name , "success" => true];
        }else{
            $json = ["msg" => "Gagal Mereset Password", "success" => false];
        }
        return response()->json($json);

    }

    public function update($id ,Request $request){
        $request->validate([
            'role_id' => 'required|exists:roles,id',
            'name' => 'required',
            'username' => 'required',
        ]);

        $user = User::find($id);
        if($user){
            $user->update([
                'name' => $request->name,
                'username' => $request->username,
                'role_id' => $request->role_id,
            ]);
            return redirect()->back()->with('success', 'Data User Berhasil Diubah');
        }else{
            return redirect()->back()->with('error', 'Data User Tidak Ditemukan');
        }
    }

    public function store(Request $request){
        $request->validate([
            'role_id' => 'required|exists:roles,id',
            'name' => 'required',
            'username' => 'required|unique:users,username,',
        ]);

        $cekRole = Role::where('id',$request->role_id)->first();

        $simpanGuru = false;
        if($cekRole->nama_roles == "Guru"){
            $dataGuru = [
                'nama_guru' => $request->name,
            ];
            $simpanGuru = MGuru::create($dataGuru);
        }
        $guruId = null;
        if($simpanGuru == true){
            $guruId = $simpanGuru->id ?? null;
        }

        $user = User::create([
            'name' => $request->name,
            'username' => $request->username,
            'password' => Hash::make($request->username),
            'guru_id' => $guruId,
            'role_id' => $request->role_id,
        ]);

        if($user){
            return redirect()->back()->with('success', 'Data User Berhasil Diubah');
        }else{
            return redirect()->back()->with('error', 'Data User Tidak Ditemukan');
        }
    }


    public function destroy($id){
        $user = User::find($id);

        if($user && $user->role_id == 2){
            $cekNip = $user->nip != null ? $user->nip : $user->id;
            $guru = MGuru::where('nip', $cekNip)->first();
            if($guru){
                $guru->delete();
                $user->delete();
                return redirect()->back()->with('success', 'Data User Berhasil Dihapus');
            }else{
                $user->delete();
                return redirect()->back()->with('success', 'Data User Berhasil Dihapus');
            }
        }else{
            return redirect()->back()->with('error', 'Data User Tidak Ditemukan');
        }
    }

    public function update_status(Request $request){
    $cariUser = User::find($request->id);

    if($cariUser){
        $cariUser->update([
            'status' => $request->status
        ]);
     $json = ["msg" => "Status User Berhasil Diubah", "success" => true];
    }else{
        $json = ["msg" => "Status User Gagal Diubah", "success" => false];
    }

    return response()->json($json);
    }
}
