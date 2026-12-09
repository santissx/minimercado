<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class listacontroller extends Controller
{
    public function mostrar(Request $request)
    {
        // Capturamos el texto de búsqueda, ordenamiento y checkboxes de ubicación
        $search = $request->input('search');
        $sort = $request->input('sort');
        $ubicaciones = $request->input('ubicaciones', []);
        if (!is_array($ubicaciones)) {
            $ubicaciones = [];
        }

        // 1. Iniciamos la consulta limpia sobre la tabla productos
        $query = DB::table('productos');

        if (!empty($search)) {
            // Normalizamos el string de la URL: pasamos a minúsculas y limpiamos espacios múltiples
            $busquedaLimpia = trim(preg_replace('/\s+/', ' ', mb_strtolower($search, 'UTF-8')));

            // Separamos por palabras individuales ("lampara", "12w")
            $palabras = array_filter(explode(' ', $busquedaLimpia));

            $query->where(function ($q) use ($palabras) {
                foreach ($palabras as $palabra) {

                    // Quitamos las tildes y el acento suelto ´ de la palabra que busca el usuario
                    $palabraSinTilde = str_replace(
                        ['á', 'é', 'í', 'ó', 'ú', '´'],
                        ['a', 'e', 'i', 'o', 'u', ''],
                        $palabra
                    );

                    // Reemplazamos virtualmente las tildes en la columna 'nombre' de la BD antes de comparar
                    $columnaNombreLimpia = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(productos.nombre, 'á', 'a'), 'é', 'e'), 'í', 'i'), 'ó', 'o'), 'ú', 'u'), '´', ''))";

                    $q->where(function ($subQ) use ($columnaNombreLimpia, $palabraSinTilde, $palabra) {
                        $subQ->where(DB::raw($columnaNombreLimpia), 'LIKE', '%' . $palabraSinTilde . '%')
                            ->orWhere('productos.codigo', 'LIKE', '%' . $palabra . '%')
                            ->orWhere('productos.codigo_barra', 'LIKE', '%' . $palabra . '%');
                    });
                }
            });
        }

        // Ordenar por stock si el usuario lo solicita
        if ($sort === 'stock_asc') {
            $query->orderBy('productos.stock', 'asc');
        } elseif ($sort === 'stock_desc') {
            $query->orderBy('productos.stock', 'desc');
        }

        // 2. Obtenemos los productos correctos
        $productosFiltrados = $query->get();

        // 3. Adjuntamos categoría, proveedor y datos de estantería de manera individual
        $productosMapeados = [];
        foreach ($productosFiltrados as $producto) {
            $categoriaNombre = DB::table('categorias')
                ->where('id_categoria', $producto->id_categoria)
                ->value('categoria');

            $proveedorNombre = DB::table('proveedores')
                ->where('id_proveedor', $producto->id_proveedor)
                ->value('nombre');

            $estanteria = null;
            if (!empty($producto->id_estanteria)) {
                $estanteria = DB::table('estanterias')
                    ->where('id_estanteria', $producto->id_estanteria)
                    ->first();
            }

            $producto->categoria = $categoriaNombre ?? 'Sin categoría';
            $producto->nombre_proveedor = $proveedorNombre ?? 'Sin proveedor';
            $producto->estanteria_identificador = $estanteria->identificador ?? null;
            $producto->estanteria_pasillo = $estanteria->pasillo ?? null;

            $productosMapeados[] = $producto;
        }

        $productos = collect($productosMapeados);

        // 4. Aplicamos filtro por checkboxes de ubicación (formato "pasillo-posicion", ej: "1-1")
        if (!empty($ubicaciones)) {
            $paresSeleccionados = [];
            foreach ($ubicaciones as $clave) {
                $partes = explode('-', (string) $clave, 2);
                if (count($partes) === 2 && is_numeric($partes[1])) {
                    $paresSeleccionados[] = [
                        'pasillo'  => trim($partes[0]),
                        'posicion' => (int) $partes[1],
                    ];
                }
            }

            if (!empty($paresSeleccionados)) {
                $productos = $productos->filter(function ($prod) use ($paresSeleccionados) {
                    if (empty($prod->estanteria_pasillo) || empty($prod->posicion_estanteria)) {
                        return false;
                    }

                    foreach ($paresSeleccionados as $par) {
                        if ((string) $prod->estanteria_pasillo === $par['pasillo']
                            && (int) $prod->posicion_estanteria === $par['posicion']) {
                            return true;
                        }
                    }

                    return false;
                })->values();
            }
        }

        $proveedores = DB::table('proveedores')
            ->where('estado', 'activo')
            ->get();

        $categorias = DB::table('categorias')->get();

        $estanterias = DB::table('estanterias')
            ->where('estado', 'activo')
            ->orderBy('pasillo')
            ->orderBy('identificador')
            ->get();

        $ubicacionesDisponibles = DB::table('productos')
            ->join('estanterias', 'productos.id_estanteria', '=', 'estanterias.id_estanteria')
            ->whereNotNull('productos.posicion_estanteria')
            ->select(
                'estanterias.identificador',
                'estanterias.pasillo',
                'productos.posicion_estanteria'
            )
            ->distinct()
            ->orderBy('estanterias.pasillo')
            ->orderBy('estanterias.identificador')
            ->orderBy('productos.posicion_estanteria')
            ->get();

        return view('lista', [
            'productos'              => $productos,
            'proveedores'            => $proveedores,
            'categorias'             => $categorias,
            'estanterias'            => $estanterias,
            'ubicacionesDisponibles' => $ubicacionesDisponibles,
            'ubicacionesSeleccionadas' => $ubicaciones,
            'search'                 => $search,
            'sort'                   => $sort,
        ]);
    }

    public function agregar(Request $request)
    {
        $request->validate([
            'nombre'              => 'required|string|max:255',
            'codigo'              => 'required|string|max:255|unique:productos,codigo',
            'codigo_barra'        => 'required|string|max:255|unique:productos,codigo_barra',
            'precio_lista'        => 'required|numeric|regex:/^\d{1,10}(\.\d{0,2})?$/',
            'precio_venta'        => 'required|numeric|regex:/^\d{1,10}(\.\d{0,2})?$/',
            'id_proveedor'        => 'required|int|min:1',
            'id_categoria'        => 'required|int|min:1',
            'stock'               => 'required|int',
            'id_estanteria'       => 'nullable|integer|exists:estanterias,id_estanteria',
            'posicion_estanteria' => 'nullable|integer|min:1',
        ], [
            'codigo.unique'       => '¡Atención! El Código ingresado ya está asignado a otro producto existente.',
            'codigo_barra.unique' => '¡Atención! El Código de Barra ingresado ya pertenece a un artículo del inventario.',
        ]);

        $ubicacion = $this->resolverUbicacion($request);

        DB::table('productos')->insert(array_merge([
            'nombre'       => $request->input('nombre'),
            'codigo'       => $request->input('codigo'),
            'codigo_barra' => $request->input('codigo_barra'),
            'precio_lista' => $request->input('precio_lista'),
            'precio_venta' => $request->input('precio_venta'),
            'id_proveedor' => $request->input('id_proveedor'),
            'id_categoria' => $request->input('id_categoria'),
            'stock'        => $request->input('stock'),
            'estado'       => 'activo',
        ], $ubicacion));

        return redirect()->route('views.lista')->with('success', 'Producto agregado correctamente.');
    }

    public function modificar(Request $request)
    {
        $id_producto = $request->input('id_producto');

        $request->validate([
            'id_producto'         => 'required|exists:productos,id_producto|int',
            'nombre'              => 'required|string|max:255',
            'codigo'              => 'required|string|max:255|unique:productos,codigo,' . $id_producto . ',id_producto',
            'codigo_barra'        => 'required|string|max:255|unique:productos,codigo_barra,' . $id_producto . ',id_producto',
            'precio_lista'        => 'required|numeric|regex:/^\d{1,10}(\.\d{0,2})?$/',
            'precio_venta'        => 'required|numeric|regex:/^\d{1,10}(\.\d{0,2})?$/',
            'id_proveedor'        => 'required|int|min:1',
            'id_categoria'        => 'required|int|min:1',
            'stock'               => 'required|int',
            'estado'              => 'nullable|string|max:255',
            'id_estanteria'       => 'nullable|integer|exists:estanterias,id_estanteria',
            'posicion_estanteria' => 'nullable|integer|min:1',
        ], [
            'codigo.unique'       => '¡Atención! El Código ingresado ya está asignado a otro producto existente.',
            'codigo_barra.unique' => '¡Atención! El Código de Barra ingresado ya pertenece a un artículo del inventario.',
        ]);

        $ubicacion = $this->resolverUbicacion($request);

        DB::table('productos')
            ->where('id_producto', $id_producto)
            ->update(array_merge([
                'nombre'       => $request->input('nombre'),
                'codigo'       => $request->input('codigo'),
                'codigo_barra' => $request->input('codigo_barra'),
                'precio_lista' => $request->input('precio_lista'),
                'precio_venta' => $request->input('precio_venta'),
                'id_proveedor' => $request->input('id_proveedor'),
                'id_categoria' => $request->input('id_categoria'),
                'stock'        => $request->input('stock'),
                'estado'       => $request->input('estado'),
            ], $ubicacion));

        return redirect()->route('views.lista', [
            'search'      => $request->query('search'),
            'sort'        => $request->query('sort'),
            'ubicaciones' => $request->query('ubicaciones'),
        ])->with('success', 'Producto modificado con éxito.');
    }

    public function borrar(Request $request, $id_producto)
    {
        DB::table('productos')
            ->where('id_producto', $id_producto)
            ->update(['estado' => 'desactivado']);

        return redirect()->route('views.lista', [
            'search'      => $request->query('search'),
            'sort'        => $request->query('sort'),
            'ubicaciones' => $request->query('ubicaciones'),
        ])->with('success', 'Producto desactivado con éxito.');
    }

    public function aumentarPrecioPorProveedor(Request $request)
    {
        $validated = $request->validate([
            'id_proveedor' => 'required|exists:proveedores,id_proveedor',
            'porcentaje'   => 'required|numeric|min:0',
        ]);

        $porcentaje = $validated['porcentaje'];

        DB::table('productos')
            ->where('id_proveedor', $request->input('id_proveedor'))
            ->update(['precio_venta' => DB::raw('precio_venta * (1 + ' . ($porcentaje / 100) . ')')]);

        return redirect()->back()->with('success', 'Los precios se han actualizado correctamente.');
    }

    public function aumentarPreciolistaPorProveedor(Request $request)
    {
        $validated = $request->validate([
            'id_proveedor' => 'required|exists:proveedores,id_proveedor',
            'porcentaje'   => 'required|numeric|min:0',
        ]);

        $porcentaje = $validated['porcentaje'];

        DB::table('productos')
            ->where('id_proveedor', $request->input('id_proveedor'))
            ->update(['precio_lista' => DB::raw('precio_lista * (1 + ' . ($porcentaje / 100) . ')')]);

        return redirect()->back()->with('success', 'Los precios se han actualizado correctamente.');
    }

    private function resolverUbicacion(Request $request): array
    {
        $idEstanteria = $request->input('id_estanteria');
        $posicion = $request->input('posicion_estanteria');

        if (empty($idEstanteria)) {
            return [
                'id_estanteria'     => null,
                'posicion_estanteria' => null,
            ];
        }

        $estanteria = DB::table('estanterias')
            ->where('id_estanteria', $idEstanteria)
            ->first();

        if (!$estanteria) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'id_estanteria' => 'La estantería seleccionada no existe.',
            ]);
        }

        $posEntero = filter_var($posicion, FILTER_VALIDATE_INT);
        if ($posEntero === false || $posEntero < 1 || $posEntero > (int) $estanteria->posiciones) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'posicion_estanteria' => "La posición debe estar entre 1 y {$estanteria->posiciones}.",
            ]);
        }

        return [
            'id_estanteria'     => (int) $idEstanteria,
            'posicion_estanteria' => $posEntero,
        ];
    }
}